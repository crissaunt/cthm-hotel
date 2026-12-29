<?php

namespace App\Support;

use App\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The rooms, stays and room blocks of one property between two dates, read once. Any number of room types and stays
 * within those dates can then be checked without asking the database again. RoomAvailability holds the rules.
 */
final class RoomWindow
{
    /**
     * @param  array<int, int>  $usable  rooms that are not out of order, by room type id
     * @param  Collection<int, Collection<int, object>>  $stays  by room type id
     * @param  Collection<int, Collection<int, object>>  $blocks  by room type id
     */
    private function __construct(
        private readonly array $usable,
        private readonly Collection $stays,
        private readonly Collection $blocks,
    ) {}

    /**
     * @param  int|null  $roomTypeId  Only this room type, or every type of the property.
     */
    public static function load(Property $property, string $from, string $until, ?int $roomTypeId = null, ?int $exceptReservationId = null): self
    {
        $usable = DB::table('rooms')
            ->where('property_id', $property->getKey())
            ->when($roomTypeId !== null, fn (Builder $query) => $query->where('room_type_id', $roomTypeId))
            ->where(fn (Builder $query) => $query->whereNull('housekeeping_status')->orWhere('housekeeping_status', '!=', 'Out of Order'))
            ->groupBy('room_type_id')
            ->selectRaw('room_type_id, count(*) as total')
            ->pluck('total', 'room_type_id')
            ->map(fn (mixed $total): int => (int) $total)
            ->all();

        $stays = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->when($roomTypeId !== null, fn (Builder $query) => $query->where('room_type_id', $roomTypeId))
            ->whereNotIn('status', RoomAvailability::NOT_HOLDING)
            ->when($exceptReservationId !== null, fn (Builder $query) => $query->where('id', '!=', $exceptReservationId))
            ->where('check_in_date', '<', $until)
            ->where('check_out_date', '>', $from)
            ->get(['room_type_id', 'check_in_date', 'check_out_date']);

        // Active room blocks on rooms that are not already out of order (those are left out above).
        $blocks = DB::table('room_blocks')
            ->join('rooms', 'rooms.id', '=', 'room_blocks.room_id')
            ->where('room_blocks.property_id', $property->getKey())
            ->when($roomTypeId !== null, fn (Builder $query) => $query->where('rooms.room_type_id', $roomTypeId))
            ->where('room_blocks.block_status', 'Active')
            ->where('room_blocks.from_date', '<', $until)
            ->where('room_blocks.to_date', '>=', $from)
            ->where(fn (Builder $query) => $query->whereNull('rooms.housekeeping_status')->orWhere('rooms.housekeeping_status', '!=', 'Out of Order'))
            ->get(['rooms.room_type_id', 'room_blocks.from_date', 'room_blocks.to_date']);

        return new self($usable, $stays->groupBy('room_type_id'), $blocks->groupBy('room_type_id'));
    }

    /**
     * Rooms of the type that are free on every night of the stay. The stay must lie within the loaded dates.
     */
    public function freeRooms(int $roomTypeId, string $checkIn, string $checkOut): int
    {
        $stays = $this->stays->get($roomTypeId, collect());
        $blocks = $this->blocks->get($roomTypeId, collect());
        $busiestNight = 0;
        $end = CarbonImmutable::parse($checkOut);

        for ($night = CarbonImmutable::parse($checkIn); $night->lessThan($end); $night = $night->addDay()) {
            $date = $night->toDateString();
            $taken = $stays->filter(fn (object $stay): bool => (string) $stay->check_in_date <= $date && (string) $stay->check_out_date > $date)->count();
            $blocked = $blocks->filter(fn (object $block): bool => (string) $block->from_date <= $date && (string) $block->to_date >= $date)->count();
            $busiestNight = max($busiestNight, $taken + $blocked);
        }

        return max(0, ($this->usable[$roomTypeId] ?? 0) - $busiestNight);
    }
}
