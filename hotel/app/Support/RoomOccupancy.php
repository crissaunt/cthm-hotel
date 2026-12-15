<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Whether a room is taken by a guest. A guest still checked in after their departure date (an overstay)
 * keeps the room until they are checked out, whatever the dates on the booking say.
 */
final class RoomOccupancy
{
    private const NOT_LIVE = ['Cancelled', 'Checked Out', 'No Show'];

    /**
     * True when no live stay in the room overlaps the nights from $checkIn to $checkOut, ignoring one reservation.
     * A stay that starts on or before the business date also needs the room's current guest to have left.
     */
    public static function isFree(int $roomId, string $checkIn, string $checkOut, int $exceptReservationId, string $businessDate): bool
    {
        // A block covers its first and last night, both included, so it overlaps a stay that starts on its last night.
        $blocked = DB::table('room_blocks')
            ->where('room_id', $roomId)
            ->where('block_status', 'Active')
            ->where('from_date', '<', $checkOut)
            ->where('to_date', '>=', $checkIn)
            ->exists();

        if ($blocked) {
            return false;
        }

        return ! DB::table('reservations')
            ->where('room_id', $roomId)
            ->where('id', '!=', $exceptReservationId)
            ->whereNotIn('status', self::NOT_LIVE)
            ->where('check_in_date', '<', $checkOut)
            ->where(fn (Builder $overlap) => $overlap
                ->where('check_out_date', '>', $checkIn)
                ->when($checkIn <= $businessDate, fn (Builder $now) => $now->orWhere('status', 'Checked In')))
            ->exists();
    }

    /**
     * Room numbers, among the given rooms, that a guest is checked into now, leaving out the given stays.
     *
     * @param  iterable<int|string>  $roomIds
     * @param  iterable<int|string>  $exceptReservationIds
     * @return Collection<int, string>
     */
    public static function occupiedRooms(iterable $roomIds, iterable $exceptReservationIds = []): Collection
    {
        return DB::table('reservations')
            ->join('rooms', 'rooms.id', '=', 'reservations.room_id')
            ->whereIn('reservations.room_id', collect($roomIds)->all())
            ->whereNotIn('reservations.id', collect($exceptReservationIds)->all())
            ->where('reservations.status', 'Checked In')
            ->orderBy('rooms.room_number')
            ->distinct()
            ->pluck('rooms.room_number')
            ->map(fn (mixed $number): string => (string) $number)
            ->values();
    }
}
