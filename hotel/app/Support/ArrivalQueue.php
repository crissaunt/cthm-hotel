<?php

namespace App\Support;

use App\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Early arrival queue: guests with a confirmed booking who have arrived before their room is ready.
 *
 * The booking stays Confirmed while the guest waits. The queue status is worked out from the room:
 * Arrived – Waiting (no room assigned yet), Room Pending (the room is occupied, dirty, being cleaned or out
 * of order) or Ready for Check-in (vacant and clean or inspected). Housekeeping cleans a queued room first.
 */
final class ArrivalQueue
{
    public const ARRIVED_WAITING = 'Arrived – Waiting';

    public const ROOM_PENDING = 'Room Pending';

    public const READY = 'Ready for Check-in';

    /**
     * Ends the open queue entry of the given bookings, for example when they check in.
     *
     * @param  iterable<int|string>  $reservationIds
     */
    public static function end(iterable $reservationIds): void
    {
        DB::table('reservations')
            ->whereIn('id', collect($reservationIds)->all())
            ->whereNotNull('queued_at')
            ->whereNull('queue_ended_at')
            ->update(['queue_ended_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Whether a queued guest is waiting for this room now.
     */
    public static function guestQueuedFor(int $roomId): bool
    {
        return DB::table('reservations')
            ->where('room_id', $roomId)
            ->where('status', 'Confirmed')
            ->whereNotNull('queued_at')
            ->whereNull('queue_ended_at')
            ->exists();
    }

    /**
     * Makes the room's cleaning urgent. An open cleaning task is raised to Urgent; a vacant dirty room with no
     * open task gets a new Urgent clean. A room with a guest still in it is left alone: its clean is made
     * Urgent when that guest checks out (see Housekeeping::queueCheckoutClean).
     */
    public static function rushCleaning(int $propertyId, int $roomId, int $reservationId): void
    {
        $openCleans = DB::table('housekeeping_tasks')
            ->where('room_id', $roomId)
            ->whereIn('task_type', Housekeeping::CLEANING_TYPES)
            ->whereIn('status', Housekeeping::OPEN_STATUSES);

        if ((clone $openCleans)->exists()) {
            (clone $openCleans)
                ->where('priority', '!=', 'Urgent')
                ->update(['priority' => 'Urgent', 'due_by' => Housekeeping::dueBy('Urgent'), 'updated_at' => now()]);

            return;
        }

        $housekeepingStatus = DB::table('rooms')->where('id', $roomId)->value('housekeeping_status');

        if ($housekeepingStatus !== 'Dirty' || RoomOccupancy::occupiedRooms([$roomId])->isNotEmpty()) {
            return;
        }

        Housekeeping::createTask($propertyId, $roomId, 'Checkout Clean', 'Urgent', ['reservation_id' => $reservationId]);
    }

    /**
     * The open queue of a property, rushed guests first, then VIPs, then in order of arrival.
     */
    public static function openQueue(Property $property): Builder
    {
        return self::stays($property)
            ->whereNotNull('reservations.queued_at')
            ->whereNull('reservations.queue_ended_at')
            ->orderByDesc('reservations.queue_rush')
            ->orderByRaw('case when guests.vip = ? or guests.vip_level_id is not null then 0 else 1 end', [true])
            ->orderBy('reservations.queued_at')
            ->orderBy('reservations.id');
    }

    /**
     * Confirmed bookings of this property with their guest, room type and assigned room.
     */
    public static function stays(Property $property): Builder
    {
        return DB::table('reservations')
            ->join('room_types', 'room_types.id', '=', 'reservations.room_type_id')
            ->leftJoin('rooms', 'rooms.id', '=', 'reservations.room_id')
            ->leftJoin('guests', 'guests.id', '=', 'reservations.guest_id')
            ->where('reservations.property_id', $property->getKey())
            ->where('reservations.status', 'Confirmed')
            ->select([
                'reservations.id',
                'reservations.code',
                'reservations.guest_name',
                'reservations.room_id',
                'reservations.room_type_id',
                'reservations.check_in_date',
                'reservations.check_out_date',
                'reservations.eta',
                'reservations.special_requests',
                'reservations.queued_at',
                'reservations.queue_expected_ready_at',
                'reservations.queue_rush',
                'reservations.queue_contact',
                'reservations.queue_note',
                'room_types.room_type_name',
                'rooms.room_number',
                'rooms.housekeeping_status',
                'guests.vip',
                'guests.vip_level_id',
            ]);
    }

    /**
     * The queue rows as the screens show them: who is waiting, for how long, what the room is doing and the
     * queue status that follows from it.
     *
     * @param  Collection<int, object>  $rows
     * @return list<array<string, mixed>>
     */
    public static function describe(Collection $rows): array
    {
        $now = CarbonImmutable::now();
        $roomIds = $rows->pluck('room_id')->filter()->values();
        $occupiedNumbers = RoomOccupancy::occupiedRooms($roomIds, $rows->pluck('id'));

        // Open cleaning tasks of these rooms, so the screens can show "Cleaning" and the task's priority.
        $cleans = DB::table('housekeeping_tasks')
            ->whereIn('room_id', $roomIds->all())
            ->whereIn('task_type', Housekeeping::CLEANING_TYPES)
            ->whereIn('status', Housekeeping::OPEN_STATUSES)
            ->orderBy('id')
            ->get(['room_id', 'code', 'status', 'priority'])
            ->keyBy('room_id');

        return $rows->map(function (object $row) use ($now, $occupiedNumbers, $cleans): array {
            $occupied = $row->room_id !== null && $occupiedNumbers->contains($row->room_number);
            $clean = $row->room_id !== null ? $cleans->get($row->room_id) : null;
            $state = self::roomState($row, $occupied, $clean);
            $queuedAt = CarbonImmutable::parse($row->queued_at);
            $expectedReady = $row->queue_expected_ready_at !== null ? CarbonImmutable::parse($row->queue_expected_ready_at) : null;

            return [
                'id' => (int) $row->id,
                'code' => (string) $row->code,
                'guest' => (string) $row->guest_name,
                'vip' => (bool) $row->vip || $row->vip_level_id !== null,
                'rush' => (bool) $row->queue_rush,
                'special_requests' => $row->special_requests,
                'room_type' => (string) $row->room_type_name,
                'room_type_id' => (int) $row->room_type_id,
                'room_id' => $row->room_id !== null ? (int) $row->room_id : null,
                'room' => $row->room_number,
                'room_code' => self::roomCode($row, $occupied),
                'room_state' => $state,
                'housekeeping_status' => $row->housekeeping_status,
                'cleaning_task' => $clean !== null ? ['code' => (string) $clean->code, 'status' => (string) $clean->status, 'priority' => (string) $clean->priority] : null,
                'queue_status' => match ($state) {
                    'no_room' => self::ARRIVED_WAITING,
                    'ready' => self::READY,
                    default => self::ROOM_PENDING,
                },
                'eta' => $row->eta,
                'arrived_at' => $queuedAt->toIso8601String(),
                'waited_minutes' => (int) $queuedAt->diffInMinutes($now),
                'expected_ready_at' => $expectedReady?->toIso8601String(),
                'overdue' => $expectedReady !== null && $expectedReady->lessThan($now) && $state !== 'ready',
                'contact' => $row->queue_contact,
                'note' => $row->queue_note,
            ];
        })->values()->all();
    }

    /**
     * no_room, occupied (the last guest has not checked out), out_of_order, cleaning (a clean is in
     * progress), dirty, or ready (vacant and clean or inspected, so check-in can go ahead).
     */
    private static function roomState(object $row, bool $occupied, ?object $clean): string
    {
        if ($row->room_id === null) {
            return 'no_room';
        }

        if ($occupied) {
            return 'occupied';
        }

        if ($row->housekeeping_status === 'Out of Order') {
            return 'out_of_order';
        }

        if (RoomReadiness::blocksCheckIn($row->housekeeping_status)) {
            return $clean !== null && $clean->status === 'In Progress' ? 'cleaning' : 'dirty';
        }

        return 'ready';
    }

    /**
     * The front office room status code: OOO, or O/V (occupied or vacant) then C/D (clean or dirty).
     * An inspected room counts as clean.
     */
    private static function roomCode(object $row, bool $occupied): ?string
    {
        if ($row->room_id === null) {
            return null;
        }

        if ($row->housekeeping_status === 'Out of Order') {
            return 'OOO';
        }

        return ($occupied ? 'O' : 'V').($row->housekeeping_status === 'Dirty' ? 'D' : 'C');
    }
}
