<?php

namespace App\Http\Controllers\Housekeeping;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use App\Support\Housekeeping;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The housekeeping portal's room board, room status changes, housekeeper list and daily summary.
 */
class HousekeepingBoardController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly BusinessDate $businessDate,
    ) {}

    /**
     * Every room with its status, the guest in it, whether a guest leaves or arrives today, and its open task.
     */
    public function board(Property $property): JsonResponse
    {
        $today = $this->businessDate->current($property)->toDateString();

        $rooms = DB::table('rooms')
            ->join('room_types', 'room_types.id', '=', 'rooms.room_type_id')
            ->where('rooms.property_id', $property->getKey())
            ->orderBy('rooms.floor')
            ->orderBy('rooms.room_number')
            ->get(['rooms.id', 'rooms.room_number', 'rooms.floor', 'rooms.housekeeping_status', 'rooms.occupancy_status', 'rooms.notes', 'room_types.room_type_name']);

        $inHouse = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('status', 'Checked In')
            ->whereNotNull('room_id')
            ->get(['room_id', 'guest_name', 'check_out_date'])
            ->keyBy('room_id');

        $arriving = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->whereIn('status', ['Confirmed'])
            ->whereDate('check_in_date', $today)
            ->whereNotNull('room_id')
            ->pluck('room_id')
            ->flip();

        $tasks = DB::table('housekeeping_tasks')
            ->leftJoin('users', 'users.id', '=', 'housekeeping_tasks.assigned_to_user_id')
            ->where('housekeeping_tasks.property_id', $property->getKey())
            ->whereIn('housekeeping_tasks.status', Housekeeping::OPEN_STATUSES)
            ->orderBy('housekeeping_tasks.id')
            ->get(['housekeeping_tasks.id', 'housekeeping_tasks.code', 'housekeeping_tasks.room_id', 'housekeeping_tasks.task_type', 'housekeeping_tasks.priority', 'housekeeping_tasks.status', 'housekeeping_tasks.assignment_status', 'housekeeping_tasks.assigned_to_user_id', 'housekeeping_tasks.due_by', 'users.name as assignee'])
            ->groupBy('room_id');

        $data = $rooms->map(function (object $room) use ($inHouse, $arriving, $tasks, $today): array {
            $stay = $inHouse->get($room->id);
            $task = $tasks->get($room->id)?->first();

            return [
                'id' => (int) $room->id,
                'room_number' => (string) $room->room_number,
                'floor' => $room->floor,
                'room_type' => (string) $room->room_type_name,
                'housekeeping_status' => $room->housekeeping_status ?? 'Clean',
                'occupied' => $stay !== null,
                'guest' => $stay?->guest_name,
                'due_out' => $stay !== null && substr((string) $stay->check_out_date, 0, 10) <= $today,
                'arriving' => $arriving->has($room->id),
                'notes' => $room->notes,
                'task' => $task === null ? null : [
                    'id' => (int) $task->id,
                    'code' => (string) $task->code,
                    'task_type' => (string) $task->task_type,
                    'priority' => (string) $task->priority,
                    'status' => (string) $task->status,
                    'assignment_status' => (string) $task->assignment_status,
                    'assigned_to_user_id' => $task->assigned_to_user_id ? (int) $task->assigned_to_user_id : null,
                    'assignee' => $task->assignee,
                    'overdue' => $task->due_by !== null && now()->greaterThan($task->due_by),
                ],
            ];
        })->values();

        return response()->json(['data' => $data, 'meta' => ['business_date' => $today]]);
    }

    /**
     * Sets a room's housekeeping status. Clean and Dirty need housekeeping.update; Inspected and
     * Out of Order need housekeeping.supervise. Only a Clean room can be inspected, and a room with
     * a guest in it cannot be taken out of service.
     */
    public function updateStatus(Request $request, Property $property, int $room): JsonResponse
    {
        $validated = $request->validate([
            'housekeeping_status' => ['required', 'string', 'in:'.implode(',', [...Housekeeping::ATTENDANT_STATUSES, ...Housekeeping::SUPERVISOR_STATUSES])],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $status = $validated['housekeeping_status'];

        /** @var User $user */
        $user = $request->user();

        if (in_array($status, Housekeeping::SUPERVISOR_STATUSES, true) && ! $user->hasPermission('housekeeping.supervise')) {
            abort(Response::HTTP_FORBIDDEN, "Only a housekeeping supervisor can set a room to {$status}.");
        }

        $record = DB::table('rooms')
            ->where('property_id', $property->getKey())
            ->where('id', $room)
            ->first(['id', 'room_number', 'housekeeping_status']);

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        if ($status === 'Inspected' && ! in_array($record->housekeeping_status, ['Clean', 'Inspected'], true)) {
            throw ValidationException::withMessages(['housekeeping_status' => "Room {$record->room_number} is {$record->housekeeping_status}. Only a Clean room can be inspected."]);
        }

        if ($status === 'Out of Order') {
            $guestIn = DB::table('reservations')->where('room_id', $record->id)->where('status', 'Checked In')->exists();

            if ($guestIn) {
                throw ValidationException::withMessages(['housekeeping_status' => 'A guest is in this room.']);
            }
        }

        DB::table('rooms')->where('id', $record->id)->update([
            'housekeeping_status' => $status,
            'updated_at' => now(),
        ]);

        $this->audit->record('room.housekeeping_changed', null, array_filter([
            'room' => $record->room_number,
            'from' => $record->housekeeping_status,
            'to' => $status,
            'reason' => $validated['reason'] ?? null,
        ]), $property);

        return response()->json(['data' => ['id' => (int) $record->id, 'housekeeping_status' => $status]]);
    }

    /**
     * Active staff assigned to this hotel who can do housekeeping: the people a supervisor can give a room to.
     */
    public function housekeepers(Property $property): JsonResponse
    {
        $staff = User::query()
            ->where('is_active', true)
            ->whereHas('properties', fn ($query) => $query->whereKey($property->getKey()))
            ->whereHas('roles.permissions', fn ($query) => $query->where('key', 'housekeeping.update'))
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        return response()->json(['data' => $staff->map(fn (User $user): array => [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'email' => (string) $user->email,
        ])->values()]);
    }

    /**
     * The day's housekeeping report for the business date: room statuses, departures and arrivals,
     * tasks done per housekeeper, inspections, open maintenance and lost property.
     */
    public function summary(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $date = $validated['date'] ?? $this->businessDate->current($property)->toDateString();
        $dayStart = $date.' 00:00:00';
        $dayEnd = $date.' 23:59:59';
        $propertyId = $property->getKey();

        $rooms = DB::table('rooms')->where('property_id', $propertyId)
            ->selectRaw('housekeeping_status as status, count(*) as total')
            ->groupBy('housekeeping_status')
            ->pluck('total', 'status')
            ->map(fn ($total): int => (int) $total);

        $tasks = DB::table('housekeeping_tasks')->where('property_id', $propertyId);

        $done = (clone $tasks)
            ->leftJoin('users', 'users.id', '=', 'housekeeping_tasks.assigned_to_user_id')
            ->whereIn('housekeeping_tasks.status', ['Done', 'Verified'])
            ->whereBetween('housekeeping_tasks.completed_on', [$dayStart, $dayEnd])
            ->get(['housekeeping_tasks.task_type', 'housekeeping_tasks.breached', 'housekeeping_tasks.inspection_result', 'users.name as housekeeper']);

        $failed = (clone $tasks)
            ->where('task_type', 'Inspection')
            ->where('inspection_result', 'Failed')
            ->whereBetween('updated_at', [$dayStart, $dayEnd])
            ->count();

        $byHousekeeper = $done->where('task_type', '!=', 'Inspection')
            ->groupBy(fn (object $task): string => $task->housekeeper ?? 'Unassigned')
            ->map(fn ($group, string $name): array => [
                'name' => $name,
                'done' => $group->count(),
                'late' => $group->where('breached', true)->count(),
            ])
            ->sortByDesc('done')
            ->values();

        $open = (clone $tasks)->whereIn('status', Housekeeping::OPEN_STATUSES);

        return response()->json(['data' => [
            'date' => $date,
            'rooms' => $rooms,
            'departures' => DB::table('reservations')->where('property_id', $propertyId)->whereDate('check_out_date', $date)->whereIn('status', ['Checked In', 'Checked Out'])->count(),
            'arrivals' => DB::table('reservations')->where('property_id', $propertyId)->whereDate('check_in_date', $date)->whereIn('status', ['Confirmed', 'Checked In'])->count(),
            'tasks' => [
                'created' => (clone $tasks)->whereBetween('created_at', [$dayStart, $dayEnd])->count(),
                'done' => $done->where('task_type', '!=', 'Inspection')->count(),
                'open' => (clone $open)->count(),
                'overdue' => (clone $open)->where('due_by', '<', now())->count(),
                'unassigned' => (clone $open)->whereNull('assigned_to_user_id')->count(),
            ],
            'inspections' => [
                'passed' => $done->where('task_type', 'Inspection')->where('inspection_result', 'Passed')->count(),
                'failed' => $failed,
            ],
            'by_housekeeper' => $byHousekeeper,
            'maintenance_open' => DB::table('service_tickets')->where('property_id', $propertyId)->where('category', 'Maintenance')->whereIn('status', ['Open', 'In Progress'])->count(),
            'lost_and_found_logged' => DB::table('lost_and_found_items')->where('property_id', $propertyId)->whereDate('found_on', $date)->count(),
            'lost_and_found_in_storage' => DB::table('lost_and_found_items')->where('property_id', $propertyId)->where('status', 'In Storage')->count(),
        ]]);
    }
}
