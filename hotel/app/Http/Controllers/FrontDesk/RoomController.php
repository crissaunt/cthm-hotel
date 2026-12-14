<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Housekeeping changes made from the room board: cleaning status and out-of-service.
 */
class RoomController extends Controller
{
    /** Housekeeping statuses a desk user can set. "Out of Order" is the out-of-service state. */
    private const HOUSEKEEPING_STATUSES = ['Clean', 'Dirty', 'Inspected', 'Ready', 'Out of Order'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Sets the housekeeping status of one room. A room with a guest in it cannot be taken out of service.
     */
    public function updateHousekeeping(Request $request, Property $property, int $room): JsonResponse
    {
        $validated = $request->validate([
            'housekeeping_status' => ['required', 'string', 'in:'.implode(',', self::HOUSEKEEPING_STATUSES)],
        ]);

        $record = DB::table('rooms')
            ->where('property_id', $property->getKey())
            ->where('id', $room)
            ->first(['id', 'room_number', 'housekeeping_status']);

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        if ($validated['housekeeping_status'] === 'Out of Order') {
            $guestIn = DB::table('reservations')
                ->where('room_id', $record->id)
                ->where('status', 'Checked In')
                ->exists();

            if ($guestIn) {
                throw ValidationException::withMessages(['housekeeping_status' => 'A guest is in this room.']);
            }
        }

        DB::table('rooms')->where('id', $record->id)->update([
            'housekeeping_status' => $validated['housekeeping_status'],
            'updated_at' => now(),
        ]);

        $this->audit->record('room.housekeeping_changed', null, [
            'room' => $record->room_number,
            'from' => $record->housekeeping_status,
            'to' => $validated['housekeeping_status'],
        ], $property);

        return response()->json(['data' => [
            'id' => (int) $record->id,
            'housekeeping_status' => $validated['housekeeping_status'],
        ]]);
    }
}
