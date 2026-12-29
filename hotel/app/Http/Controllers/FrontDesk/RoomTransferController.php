<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use App\Support\RoomOccupancy;
use App\Support\RoomSchedule;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moves a guest who is in house to another free room of the same room type.
 *
 * A change of room type would also change the rate, which is not built yet, so it is refused.
 */
class RoomTransferController extends Controller
{
    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Rooms the guest could move to: same room type, not out of order, and free from today to departure.
     */
    public function options(Request $request, Property $property, int $reservation): JsonResponse
    {
        $record = $this->findStay($property, $reservation);
        $from = $this->occupancyFrom($property, $record);

        $rooms = DB::table('rooms')
            ->where('property_id', $property->getKey())
            ->where('room_type_id', $record->room_type_id)
            ->when($record->room_id !== null, fn (Builder $query) => $query->where('id', '!=', $record->room_id))
            ->where(fn (Builder $usable) => $usable->whereNull('housekeeping_status')->orWhere('housekeeping_status', '!=', 'Out of Order'))
            ->orderBy('room_number')
            ->get(['id', 'room_number', 'housekeeping_status']);

        $until = (string) $record->check_out_date;
        $businessDate = $this->businessDate->current($property)->toDateString();
        $schedule = RoomSchedule::load($rooms->pluck('id'), $from, $until);

        $free = $rooms
            ->filter(fn (object $room): bool => $schedule->isFree((int) $room->id, $from, $until, (int) $record->id, $businessDate))
            ->map(fn (object $room): array => [
                'id' => (int) $room->id,
                'number' => (string) $room->room_number,
                'housekeeping' => $room->housekeeping_status,
            ])
            ->values()
            ->all();

        return response()->json(['data' => $free]);
    }

    /**
     * Moves a guest to the chosen room. When the guest is in house, the old room is freed and needs cleaning. A guest who
     * has not arrived has used neither room, so their state is left alone: someone else may still be staying in the old one.
     */
    public function transfer(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate([
            'room_id' => ['required', 'integer'],
        ]);

        $moved = DB::transaction(function () use ($validated, $property, $reservation): object {
            // Serialises room changes for this property, as bookings do.
            $this->businessDate->lockForClose($property);

            $record = $this->findStay($property, $reservation);

            if (! in_array($record->status, ['Confirmed', 'Checked In'], true)) {
                throw ValidationException::withMessages(['status' => 'Only confirmed or in-house guests can change room.']);
            }

            $room = DB::table('rooms')
                ->where('property_id', $property->getKey())
                ->where('id', $validated['room_id'])
                ->first(['id', 'room_number', 'room_type_id', 'housekeeping_status']);

            if ($room === null) {
                throw ValidationException::withMessages(['room_id' => 'Choose a room of this hotel.']);
            }

            if ((int) $room->id === (int) $record->room_id) {
                throw ValidationException::withMessages(['room_id' => 'The guest is already in this room.']);
            }

            if ($room->housekeeping_status === 'Out of Order') {
                throw ValidationException::withMessages(['room_id' => 'That room is out of order.']);
            }

            if ((int) $room->room_type_id !== (int) $record->room_type_id) {
                throw ValidationException::withMessages(['room_id' => 'Room type changes need a rate change, which is not built yet. Choose a room of the same type.']);
            }

            $from = $this->occupancyFrom($property, $record);

            if (! RoomOccupancy::isFree((int) $room->id, $from, (string) $record->check_out_date, (int) $record->id, $this->businessDate->current($property)->toDateString())) {
                throw ValidationException::withMessages(['room_id' => 'That room is taken from today until the guest leaves.']);
            }

            $previousRoom = $record->room_id !== null
                ? DB::table('rooms')->where('id', $record->room_id)->value('room_number')
                : null;

            DB::table('reservations')->where('id', $record->id)->update(['room_id' => $room->id, 'updated_at' => now()]);

            $inHouse = $record->status === 'Checked In';

            if ($inHouse && $record->room_id !== null) {
                DB::table('rooms')->where('id', $record->room_id)->update([
                    'occupancy_status' => 'Vacant',
                    'housekeeping_status' => 'Dirty',
                    'updated_at' => now(),
                ]);
            }

            if ($inHouse) {
                DB::table('rooms')->where('id', $room->id)->update(['occupancy_status' => 'Occupied', 'updated_at' => now()]);
            }

            return (object) [
                'id' => (int) $record->id,
                'code' => (string) $record->code,
                'room' => (string) $room->room_number,
                'previous_room' => $previousRoom,
            ];
        });

        $this->audit->record('reservation.room_transferred', null, [
            'code' => $moved->code,
            'from' => $moved->previous_room,
            'to' => $moved->room,
        ], $property);

        return response()->json(['data' => [
            'id' => $moved->id,
            'room' => $moved->room,
            'previous_room' => $moved->previous_room,
        ]]);
    }

    private function findStay(Property $property, int $reservation): object
    {
        $record = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('id', $reservation)
            ->first(['id', 'code', 'status', 'room_id', 'room_type_id', 'check_in_date', 'check_out_date']);

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        return $record;
    }

    /**
     * The first night the room must be free for: today, or the arrival date when it is still in the future.
     */
    private function occupancyFrom(Property $property, object $record): string
    {
        $today = $this->businessDate->current($property)->toDateString();

        return max($today, (string) $record->check_in_date);
    }
}
