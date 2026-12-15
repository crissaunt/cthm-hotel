<?php

namespace App\Support;

use App\Models\Property;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Front desk day lists for one date: arrivals, departures, no-shows, cancellations and guests in house.
 * Read only. A future date is allowed, so the desk can see the next day's arrivals.
 */
final class DayReports
{
    /** Bookings that arrive on the date. Checked Out covers a stay that arrived and left the same day. */
    private const ARRIVING = ['Confirmed', 'Checked In', 'Checked Out', 'No Show'];

    /** Bookings that leave on the date after being in the hotel. */
    private const DEPARTING = ['Checked In', 'Checked Out'];

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public static function arrivals(Property $property, string $date): Collection
    {
        return self::query($property)
            ->where('reservations.check_in_date', $date)
            ->whereIn('reservations.status', self::ARRIVING)
            ->orderBy('reservations.code')
            ->get()
            ->map(fn (object $row): array => self::present($row));
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public static function departures(Property $property, string $date): Collection
    {
        return self::query($property)
            ->where('reservations.check_out_date', $date)
            ->whereIn('reservations.status', self::DEPARTING)
            ->orderBy('reservations.code')
            ->get()
            ->map(fn (object $row): array => self::present($row));
    }

    /**
     * Bookings marked no-show for an arrival on the date.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function noShows(Property $property, string $date): Collection
    {
        return self::query($property)
            ->where('reservations.check_in_date', $date)
            ->where('reservations.status', 'No Show')
            ->orderBy('reservations.code')
            ->get()
            ->map(fn (object $row): array => self::present($row));
    }

    /**
     * Bookings cancelled on the date, by the day the cancellation was recorded.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function cancellations(Property $property, string $date): Collection
    {
        return self::query($property)
            ->where('reservations.status', 'Cancelled')
            ->whereDate('reservations.cancelled_on', $date)
            ->orderBy('reservations.code')
            ->get()
            ->map(fn (object $row): array => self::present($row));
    }

    /**
     * Stays that take a room on the night of the date. On the business date or earlier, a guest still checked in
     * counts too, so an overstay is not lost.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function inHouse(Property $property, string $date, string $businessDate): Collection
    {
        return self::query($property)
            ->where('reservations.check_in_date', '<=', $date)
            ->whereNotIn('reservations.status', RoomAvailability::NOT_HOLDING)
            ->where(fn ($night) => $night
                ->where('reservations.check_out_date', '>', $date)
                ->when($date <= $businessDate, fn ($now) => $now->orWhere('reservations.status', 'Checked In')))
            ->orderBy('rooms.room_number')
            ->orderBy('reservations.code')
            ->get()
            ->map(fn (object $row): array => self::present($row));
    }

    private static function query(Property $property): Builder
    {
        return DB::table('reservations')
            ->join('room_types', 'room_types.id', '=', 'reservations.room_type_id')
            ->leftJoin('rooms', 'rooms.id', '=', 'reservations.room_id')
            ->where('reservations.property_id', $property->getKey())
            ->select([
                'reservations.id',
                'reservations.code',
                'reservations.guest_name',
                'reservations.status',
                'reservations.check_in_date',
                'reservations.check_out_date',
                'reservations.nights',
                'reservations.adults',
                'reservations.cancellation_reason',
                'reservations.cancelled_on',
                'rooms.room_number',
                'room_types.room_type_name',
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function present(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'ref' => (string) $row->code,
            'guest' => (string) $row->guest_name,
            'room' => $row->room_number !== null ? (string) $row->room_number : null,
            'room_type' => (string) $row->room_type_name,
            'status' => (string) $row->status,
            'arrival' => (string) $row->check_in_date,
            'departure' => (string) $row->check_out_date,
            'nights' => (int) $row->nights,
            'adults' => (int) $row->adults,
            'cancellation_reason' => $row->cancellation_reason,
            'cancelled_on' => $row->cancelled_on !== null ? (string) $row->cancelled_on : null,
        ];
    }
}
