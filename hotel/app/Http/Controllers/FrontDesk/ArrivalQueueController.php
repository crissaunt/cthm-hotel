<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\ArrivalQueue;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use App\Support\RoomReadiness;
use App\Support\RoomSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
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

        $others = $this->otherReadyRooms(
            $property,
            $rows->filter(fn (object $row, int $index): bool => $queue[$index]['room_state'] !== 'ready'),
            $businessDate,
        );

        foreach ($queue as $index => $entry) {
            $queue[$index]['other_ready_rooms'] = $others[$entry['id']] ?? [];
        }

        $expected = ArrivalQueue::stays($property)
            ->where('reservations.check_in_date', '<=', $businessDate)
            ->where('reservations.check_out_date', '>', $businessDate)
            ->where(fn (Builder $query) => $query
                ->whereNull('reservations.queued_at')
                ->orWhereNotNull('reservations.queue_ended_at'))
            ->orderBy('reservations.eta')
            ->orderBy('reservations.guest_name')
            ->orderBy('reservations.id')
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
     * Ready rooms of the booked type that are free for the whole stay, for each guest whose own room is not ready.
     * The rooms and what is booked in them are read once for the whole queue.
     *
     * @param  Collection<int, object>  $rows
     * @return array<int, list<array{id: int, number: string}>> by reservation id
     */
    private function otherReadyRooms(Property $property, Collection $rows, string $businessDate): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $rooms = DB::table('rooms')
            ->where('property_id', $property->getKey())
            ->whereIn('room_type_id', $rows->pluck('room_type_id')->unique()->values())
            ->where(fn (Builder $query) => $query
                ->whereNull('housekeeping_status')
                ->orWhereNotIn('housekeeping_status', RoomReadiness::NOT_READY))
            ->orderBy('room_number')
            ->get(['id', 'room_number', 'room_type_id']);

        $date = fn (mixed $value): string => CarbonImmutable::parse($value)->toDateString();
        $schedule = RoomSchedule::load($rooms->pluck('id'), $date($rows->min('check_in_date')), $date($rows->max('check_out_date')));
        $others = [];

        foreach ($rows as $row) {
            $others[(int) $row->id] = $rooms
                ->filter(fn (object $room): bool => (int) $room->room_type_id === (int) $row->room_type_id
                    && (int) $room->id !== (int) $row->room_id
                    && $schedule->isFree((int) $room->id, $date($row->check_in_date), $date($row->check_out_date), (int) $row->id, $businessDate))
                ->take(self::MAX_OTHER_ROOMS)
                ->map(fn (object $room): array => ['id' => (int) $room->id, 'number' => (string) $room->room_number])
                ->values()
                ->all();
        }

        return $others;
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
