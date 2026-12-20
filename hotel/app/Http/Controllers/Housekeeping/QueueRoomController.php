<?php

namespace App\Http\Controllers\Housekeeping;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\ArrivalQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Housekeeping side of the early arrival queue: the rooms that arrived guests are waiting for, so they are
 * cleaned first. A room whose last guest is still in it is shown as Waiting; a vacant room that is not ready
 * is a Rush.
 */
class QueueRoomController extends Controller
{
    public function index(Request $request, Property $property): JsonResponse
    {
        $queue = ArrivalQueue::describe(ArrivalQueue::openQueue($property)->get());

        $rooms = array_values(array_map(fn (array $entry): array => [
            'room_id' => $entry['room_id'],
            'room' => $entry['room'],
            'room_type' => $entry['room_type'],
            'room_code' => $entry['room_code'],
            'room_state' => $entry['room_state'],
            'housekeeping_status' => $entry['housekeeping_status'],
            'cleaning_task' => $entry['cleaning_task'],
            'priority' => match ($entry['room_state']) {
                'occupied' => 'Waiting',
                'ready' => 'Ready',
                default => 'Rush',
            },
            'guest' => $entry['guest'],
            'vip' => $entry['vip'],
            'rush' => $entry['rush'],
            'waited_minutes' => $entry['waited_minutes'],
            'expected_ready_at' => $entry['expected_ready_at'],
            'overdue' => $entry['overdue'],
        ], array_filter($queue, fn (array $entry): bool => $entry['room_id'] !== null)));

        return response()->json(['data' => [
            'rooms' => $rooms,
            'without_room' => count($queue) - count($rooms),
        ]]);
    }
}
