<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The live stays and active blocks of some rooms, read once, to check many rooms or many stays against them.
 * RoomOccupancy explains the rules.
 */
final class RoomSchedule
{
    /**
     * @param  list<object>  $stays  with id, room_id, status, check_in_date and check_out_date
     * @param  Collection<int, Collection<int, object>>  $blocks  by room id
     */
    private function __construct(private array $stays, private readonly Collection $blocks) {}

    /**
     * @param  iterable<int|string>  $roomIds
     * @param  string  $from  The earliest first night that will be checked.
     * @param  string  $until  The latest departure that will be checked.
     */
    public static function load(iterable $roomIds, string $from, string $until): self
    {
        $ids = collect($roomIds)->map(fn (mixed $id): int => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return new self([], collect());
        }

        $stays = DB::table('reservations')
            ->whereIn('room_id', $ids)
            ->whereNotIn('status', RoomOccupancy::NOT_LIVE)
            ->where('check_in_date', '<', $until)
            // A guest still checked in after their departure date keeps the room.
            ->where(fn (Builder $overlap) => $overlap->where('check_out_date', '>', $from)->orWhere('status', 'Checked In'))
            ->get(['id', 'room_id', 'status', 'check_in_date', 'check_out_date']);

        $blocks = DB::table('room_blocks')
            ->whereIn('room_id', $ids)
            ->where('block_status', 'Active')
            ->where('from_date', '<', $until)
            ->where('to_date', '>=', $from)
            ->get(['room_id', 'from_date', 'to_date']);

        return new self($stays->all(), $blocks->groupBy('room_id'));
    }

    /**
     * True when no other live stay and no block in the room overlaps the nights from $checkIn to $checkOut. A stay that
     * starts on or before the business date also needs the room's current guest to have left.
     */
    public function isFree(int $roomId, string $checkIn, string $checkOut, int $exceptReservationId, string $businessDate): bool
    {
        // A block covers its first and last night, both included, so it overlaps a stay that starts on its last night.
        foreach ($this->blocks->get($roomId, []) as $block) {
            if ((string) $block->from_date < $checkOut && (string) $block->to_date >= $checkIn) {
                return false;
            }
        }

        foreach ($this->stays as $stay) {
            if ((int) $stay->room_id !== $roomId || (int) $stay->id === $exceptReservationId || (string) $stay->check_in_date >= $checkOut) {
                continue;
            }

            if ((string) $stay->check_out_date > $checkIn || ($checkIn <= $businessDate && $stay->status === 'Checked In')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Records that a stay is being put in a room, so the next check in the same request counts it there.
     *
     * @param  object  $stay  With id, status, check_in_date and check_out_date.
     */
    public function place(object $stay, int $roomId): void
    {
        $this->stays = array_values(array_filter($this->stays, fn (object $other): bool => (int) $other->id !== (int) $stay->id));
        $this->stays[] = (object) [
            'id' => $stay->id,
            'room_id' => $roomId,
            'status' => $stay->status,
            'check_in_date' => $stay->check_in_date,
            'check_out_date' => $stay->check_out_date,
        ];
    }
}
