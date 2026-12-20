<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\ArrivalQueue;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use App\Support\RoomOccupancy;
use App\Support\RoomReadiness;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Front desk side of the early arrival queue: guests who have arrived before their room is ready.
 * It is not the booking waitlist, which holds guests who could not get a room at all.
 */
class ArrivalQueueController extends Controller
{
    private const MAX_OTHER_ROOMS = 5;

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * The dashboard tiles, the queue in priority order, and today's expected arrivals that are not queued.
     */
    public function index(Request $request, Property $property): JsonResponse
    {
        $businessDate = $this->businessDate->current($property)->toDateString();

        $rows = ArrivalQueue::openQueue($property)->get();
        $queue = ArrivalQueue::describe($rows);

        foreach ($queue as $index => $entry) {
            $queue[$index]['other_ready_rooms'] = $entry['room_state'] === 'ready'
                ? []
                : $this->otherReadyRooms($property, $rows[$index], $businessDate);
        }

        $expected = ArrivalQueue::stays($property)
            ->where('reservations.check_in_date', '<=', $businessDate)
            ->where('reservations.check_out_date', '>', $businessDate)
            ->where(fn (Builder $query) => $query
                ->whereNull('reservations.queued_at')
                ->orWhereNotNull('reservations.queue_ended_at'))
            ->orderBy('reservations.eta')
            ->orderBy('reservations.guest_name')
            ->get()
            ->map(fn (object $row): array => [
                'id' => (int) $row->id,
                'code' => (string) $row->code,
                'guest' => (string) $row->guest_name,
                'vip' => (bool) $row->vip || $row->vip_level_id !== null,
                'room_type' => (string) $row->room_type_name,
                'room' => $row->room_number,
                'eta' => $row->eta,
            ])
            ->values()
            ->all();

        return response()->json(['data' => [
            'business_date' => $businessDate,
            'tiles' => [
                'todays_arrivals' => count($expected) + count($queue),
                'waiting' => count($queue),
                'ready' => count(array_filter($queue, fn (array $entry): bool => $entry['queue_status'] === ArrivalQueue::READY)),
                'being_cleaned' => count(array_filter($queue, fn (array $entry): bool => in_array($entry['room_state'], ['dirty', 'cleaning'], true))),
            ],
            'queue' => $queue,
            'expected' => $expected,
        ]]);
    }

    /**
     * Records that a guest with a confirmed booking for today has arrived and puts them in the queue.
     * Their room's cleaning becomes urgent.
     */
    public function store(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $this->validatedDetails($request);
        $record = $this->findStay($property, $reservation);
        $businessDate = $this->businessDate->current($property)->toDateString();

        if ($record->status !== 'Confirmed') {
            throw ValidationException::withMessages(['status' => 'Only a confirmed booking can join the early arrival queue.']);
        }

        if ((string) $record->check_in_date > $businessDate || (string) $record->check_out_date <= $businessDate) {
            throw ValidationException::withMessages(['check_in_date' => 'Only a guest arriving today can join the early arrival queue.']);
        }

        if ($record->queued_at !== null && $record->queue_ended_at === null) {
            throw ValidationException::withMessages(['status' => 'This guest is already in the early arrival queue.']);
        }

        DB::transaction(function () use ($property, $record, $validated): void {
            DB::table('reservations')->where('id', $record->id)->update([
                'queued_at' => now(),
                'queue_ended_at' => null,
                'queue_expected_ready_at' => $this->expectedReady($property, $validated['expected_ready'] ?? null),
                'queue_rush' => (bool) ($validated['rush'] ?? false),
                'queue_contact' => $validated['contact'] ?? null,
                'queue_note' => $validated['note'] ?? null,
                'updated_at' => now(),
            ]);

            if ($record->room_id !== null) {
                ArrivalQueue::rushCleaning((int) $property->getKey(), (int) $record->room_id, (int) $record->id);
            }
        });

        $this->audit->record('reservation.queued', null, [
            'code' => $record->code,
            'expected_ready' => $validated['expected_ready'] ?? null,
        ], $property);

        return response()->json(['data' => ['id' => (int) $record->id, 'queued' => true]], Response::HTTP_CREATED);
    }

    /**
     * Changes the expected ready time, the contact, the note or the rush flag of a queued guest. Only the
     * fields sent are changed, so moving a guest to the top keeps their expected time even once it has passed.
     */
    public function update(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $this->validatedDetails($request);
        $record = $this->findQueuedStay($property, $reservation);

        $changes = ['updated_at' => now()];

        if (array_key_exists('expected_ready', $validated)) {
            $changes['queue_expected_ready_at'] = $this->expectedReady($property, $validated['expected_ready']);
        }

        if (array_key_exists('rush', $validated)) {
            $changes['queue_rush'] = (bool) $validated['rush'];
        }

        if (array_key_exists('contact', $validated)) {
            $changes['queue_contact'] = $validated['contact'];
        }

        if (array_key_exists('note', $validated)) {
            $changes['queue_note'] = $validated['note'];
        }

        DB::table('reservations')->where('id', $record->id)->update($changes);

        $this->audit->record('reservation.queue_changed', null, array_merge(
            ['code' => $record->code],
            array_intersect_key($validated, array_flip(['expected_ready', 'rush'])),
        ), $property);

        return response()->json(['data' => ['id' => (int) $record->id, 'queued' => true]]);
    }

    /**
     * Takes a guest out of the queue without checking them in, for example when they leave the hotel for now.
     */
    public function destroy(Request $request, Property $property, int $reservation): JsonResponse
    {
        $record = $this->findQueuedStay($property, $reservation);

        ArrivalQueue::end([$record->id]);

        $this->audit->record('reservation.unqueued', null, ['code' => $record->code], $property);

        return response()->json(['data' => ['id' => (int) $record->id, 'queued' => false]]);
    }

    /**
     * Rooms of the same type the guest could have now: clean, empty and free for the whole stay.
     *
     * @return list<array{id: int, number: string}>
     */
    private function otherReadyRooms(Property $property, object $row, string $businessDate): array
    {
        $checkIn = CarbonImmutable::parse($row->check_in_date)->toDateString();
        $checkOut = CarbonImmutable::parse($row->check_out_date)->toDateString();

        return DB::table('rooms')
            ->where('property_id', $property->getKey())
            ->where('room_type_id', $row->room_type_id)
            ->when($row->room_id !== null, fn (Builder $query) => $query->where('id', '!=', $row->room_id))
            ->where(fn (Builder $query) => $query
                ->whereNull('housekeeping_status')
                ->orWhereNotIn('housekeeping_status', RoomReadiness::NOT_READY))
            ->orderBy('room_number')
            ->get(['id', 'room_number'])
            ->filter(fn (object $room): bool => RoomOccupancy::isFree((int) $room->id, $checkIn, $checkOut, (int) $row->id, $businessDate))
            ->take(self::MAX_OTHER_ROOMS)
            ->map(fn (object $room): array => ['id' => (int) $room->id, 'number' => (string) $room->room_number])
            ->values()
            ->all();
    }

    /**
     * @return array{expected_ready?: string|null, contact?: string|null, note?: string|null, rush?: bool|null}
     */
    private function validatedDetails(Request $request): array
    {
        return $request->validate([
            'expected_ready' => ['nullable', 'date_format:H:i'],
            'contact' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string', 'max:255'],
            'rush' => ['nullable', 'boolean'],
        ]);
    }

    /**
     * The time the guest is told the room should be ready: a clock time today in the hotel's timezone.
     */
    private function expectedReady(Property $property, ?string $time): ?CarbonImmutable
    {
        if ($time === null || $time === '') {
            return null;
        }

        $timezone = $property->timezone ?: config('app.timezone');
        $now = CarbonImmutable::now($timezone);
        $expected = CarbonImmutable::parse($now->toDateString().' '.$time, $timezone);

        if ($expected->lessThan($now->subMinute())) {
            throw ValidationException::withMessages(['expected_ready' => 'That time has already passed. Give the guest a time later today.']);
        }

        return $expected->setTimezone(config('app.timezone'));
    }

    private function findStay(Property $property, int $reservation): object
    {
        $record = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('id', $reservation)
            ->first(['id', 'code', 'status', 'room_id', 'check_in_date', 'check_out_date', 'queued_at', 'queue_ended_at']);

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        return $record;
    }

    private function findQueuedStay(Property $property, int $reservation): object
    {
        $record = $this->findStay($property, $reservation);

        if ($record->status !== 'Confirmed' || $record->queued_at === null || $record->queue_ended_at !== null) {
            throw ValidationException::withMessages(['status' => 'This guest is not in the early arrival queue.']);
        }

        return $record;
    }
}
