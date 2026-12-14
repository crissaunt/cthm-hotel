<?php

namespace App\Http\Controllers\Housekeeping;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Housekeeping;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Housekeeping tasks: the pool, taking and finishing rooms, inspections, and a supervisor's assignments.
 * A task goes Pending → In Progress → Done; an inspection that passes is Verified.
 */
class HousekeepingTaskController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Tasks, most urgent first. scope=mine (assigned to me), available (nobody has it) or open; status filters one status.
     */
    public function index(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'scope' => ['nullable', 'in:mine,available,open,all'],
            'status' => ['nullable', Rule::in(['Pending', 'In Progress', 'Done', 'Verified'])],
        ]);
        $scope = $validated['scope'] ?? 'open';

        $query = $this->query($property);

        match ($scope) {
            'mine' => $query->where('housekeeping_tasks.assigned_to_user_id', $request->user()->getKey())->whereIn('housekeeping_tasks.status', Housekeeping::OPEN_STATUSES),
            'available' => $query->whereNull('housekeeping_tasks.assigned_to_user_id')->whereIn('housekeeping_tasks.status', Housekeeping::OPEN_STATUSES),
            'open' => $query->whereIn('housekeeping_tasks.status', Housekeeping::OPEN_STATUSES),
            'all' => $query,
        };

        if (isset($validated['status'])) {
            $query->where('housekeeping_tasks.status', $validated['status']);
        }

        $rows = $query
            ->orderByRaw("case housekeeping_tasks.priority when 'Urgent' then 0 when 'High' then 1 when 'Medium' then 2 else 3 end")
            ->orderBy('housekeeping_tasks.id')
            ->limit(300)
            ->get()
            ->map(fn (object $row): array => $this->row($row))
            ->values();

        return response()->json(['data' => $rows]);
    }

    /**
     * A supervisor creates a task by hand, optionally for a named housekeeper.
     */
    public function store(Request $request, Property $property): JsonResponse
    {
        $this->requireSupervisor($request, 'create tasks');

        $validated = $request->validate([
            'room_id' => ['required', 'integer', Rule::exists('rooms', 'id')->where('property_id', $property->getKey())],
            'task_type' => ['required', Rule::in(Housekeeping::TASK_TYPES)],
            'priority' => ['required', Rule::in(Housekeeping::PRIORITIES)],
            'notes' => ['nullable', 'string', 'max:1000'],
            'assigned_to_user_id' => ['nullable', 'integer'],
        ]);

        if (! empty($validated['assigned_to_user_id'])) {
            $this->requireHousekeeper($property, (int) $validated['assigned_to_user_id']);
        }

        // An inspection checks the room's last finished clean, so a failed inspection can send the re-clean to that housekeeper.
        $cleanTaskId = $validated['task_type'] === 'Inspection'
            ? DB::table('housekeeping_tasks')
                ->where('property_id', $property->getKey())
                ->where('room_id', $validated['room_id'])
                ->whereIn('task_type', Housekeeping::CLEANING_TYPES)
                ->where('status', 'Done')
                ->orderByDesc('completed_on')
                ->orderByDesc('id')
                ->value('id')
            : null;

        $id = Housekeeping::createTask($property->getKey(), (int) $validated['room_id'], $validated['task_type'], $validated['priority'], [
            'notes' => $validated['notes'] ?? null,
            'assigned_to_user_id' => $validated['assigned_to_user_id'] ?? null,
            'clean_task_id' => $cleanTaskId,
        ]);

        $task = $this->find($property, $id);
        $this->audit->record('housekeeping.task_created', null, ['task' => $task->code, 'room' => $task->room_number, 'type' => $task->task_type], $property);

        return response()->json(['data' => $this->row($task)], Response::HTTP_CREATED);
    }

    /**
     * A supervisor makes a Stayover Clean for every occupied room that has no open task.
     */
    public function queueStayovers(Request $request, Property $property): JsonResponse
    {
        $this->requireSupervisor($request, 'create tasks');

        $rooms = DB::table('reservations')
            ->join('rooms', 'rooms.id', '=', 'reservations.room_id')
            ->where('reservations.property_id', $property->getKey())
            ->where('reservations.status', 'Checked In')
            ->where('rooms.housekeeping_status', '!=', 'Out of Order')
            ->whereNotExists(fn ($open) => $open->from('housekeeping_tasks')
                ->whereColumn('housekeeping_tasks.room_id', 'rooms.id')
                ->whereIn('housekeeping_tasks.status', Housekeeping::OPEN_STATUSES))
            ->orderBy('reservations.id')
            ->get(['rooms.id', 'reservations.id as reservation_id'])
            ->unique('id');

        foreach ($rooms as $room) {
            Housekeeping::createTask($property->getKey(), (int) $room->id, 'Stayover Clean', 'Medium', ['reservation_id' => $room->reservation_id]);
        }

        if ($rooms->isNotEmpty()) {
            $this->audit->record('housekeeping.stayovers_queued', null, ['rooms' => $rooms->count()], $property);
        }

        return response()->json(['data' => ['created' => $rooms->count()]]);
    }

    /**
     * Takes an unassigned task from the pool. Refused if someone else took it first.
     */
    public function take(Request $request, Property $property, int $task): JsonResponse
    {
        $record = $this->find($property, $task);
        $this->requireOpen($record);

        /** @var User $user */
        $user = $request->user();

        if ($record->assigned_to_user_id !== null && (int) $record->assigned_to_user_id !== $user->getKey()) {
            throw ValidationException::withMessages(['task' => "Already taken by {$record->assignee}."]);
        }

        $this->update($record, ['assigned_to_user_id' => $user->getKey(), 'assignment_status' => 'Accepted', 'reject_reason' => null]);
        $this->audit->record('housekeeping.task_taken', null, ['task' => $record->code, 'room' => $record->room_number], $property);

        return response()->json(['data' => $this->row($this->find($property, $task))]);
    }

    /**
     * The assignee sends a task they were given back to the pool, with an optional reason.
     */
    public function decline(Request $request, Property $property, int $task): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $record = $this->find($property, $task);
        $this->requireOpen($record);
        $this->requireAssignee($request, $record);

        $this->update($record, [
            'assigned_to_user_id' => null,
            'assignment_status' => 'Unassigned',
            'status' => 'Pending',
            'reject_reason' => $validated['reason'] ?? null,
        ]);
        $this->audit->record('housekeeping.task_declined', null, array_filter(['task' => $record->code, 'reason' => $validated['reason'] ?? null]), $property);

        return response()->json(['data' => $this->row($this->find($property, $task))]);
    }

    /**
     * The assignee starts work on the room.
     */
    public function start(Request $request, Property $property, int $task): JsonResponse
    {
        $record = $this->find($property, $task);
        $this->requireOpen($record);
        $this->requireAssignee($request, $record);

        $this->update($record, ['status' => 'In Progress', 'assignment_status' => 'Accepted']);

        return response()->json(['data' => $this->row($this->find($property, $task))]);
    }

    /**
     * Finishes a task. A clean leaves the room Clean. An inspection needs a supervisor:
     * it is Verified and the room becomes Inspected. A maintenance task leaves the room as it is.
     */
    public function complete(Request $request, Property $property, int $task): JsonResponse
    {
        $record = $this->find($property, $task);
        $this->requireOpen($record);

        $isInspection = $record->task_type === 'Inspection';

        if ($isInspection) {
            $this->requireSupervisor($request, 'pass an inspection');
        } else {
            $this->requireAssignee($request, $record);
        }

        DB::transaction(function () use ($record, $isInspection, $request): void {
            $this->update($record, [
                'status' => $isInspection ? 'Verified' : 'Done',
                'inspection_result' => $isInspection ? 'Passed' : null,
                'assigned_to_user_id' => $record->assigned_to_user_id ?? $request->user()->getKey(),
                'assignment_status' => 'Accepted',
                'completed_on' => now(),
                'breached' => $record->due_by !== null && now()->greaterThan($record->due_by),
            ]);

            $roomStatus = match (true) {
                $isInspection => 'Inspected',
                in_array($record->task_type, Housekeeping::CLEANING_TYPES, true) => 'Clean',
                default => null,
            };

            if ($roomStatus !== null && $record->housekeeping_status !== 'Out of Order') {
                DB::table('rooms')->where('id', $record->room_id)->update(['housekeeping_status' => $roomStatus, 'updated_at' => now()]);
            }
        });

        $this->audit->record($isInspection ? 'housekeeping.inspection_passed' : 'housekeeping.task_done', null, ['task' => $record->code, 'room' => $record->room_number], $property);

        return response()->json(['data' => $this->row($this->find($property, $task))]);
    }

    /**
     * A supervisor fails an inspection: the room goes back to Dirty and a re-clean goes to whoever cleaned it.
     */
    public function fail(Request $request, Property $property, int $task): JsonResponse
    {
        $this->requireSupervisor($request, 'fail an inspection');
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $record = $this->find($property, $task);
        $this->requireOpen($record);

        if ($record->task_type !== 'Inspection') {
            throw ValidationException::withMessages(['task' => 'Only an inspection can fail.']);
        }

        $recleanId = DB::transaction(function () use ($record, $validated, $request, $property): int {
            $this->update($record, [
                'status' => 'Done',
                'inspection_result' => 'Failed',
                'fail_reason' => $validated['reason'],
                'assigned_to_user_id' => $record->assigned_to_user_id ?? $request->user()->getKey(),
                'completed_on' => now(),
            ]);

            DB::table('rooms')->where('id', $record->room_id)->update(['housekeeping_status' => 'Dirty', 'updated_at' => now()]);

            $cleaner = $record->clean_task_id
                ? DB::table('housekeeping_tasks')->where('id', $record->clean_task_id)->value('assigned_to_user_id')
                : null;

            return Housekeeping::createTask($property->getKey(), (int) $record->room_id, 'Checkout Clean', 'High', [
                'notes' => 'Re-clean: '.$validated['reason'],
                'assigned_to_user_id' => $cleaner,
                'clean_task_id' => $record->clean_task_id,
            ]);
        });

        $this->audit->record('housekeeping.inspection_failed', null, ['task' => $record->code, 'room' => $record->room_number, 'reason' => $validated['reason']], $property);

        return response()->json(['data' => [
            'task' => $this->row($this->find($property, $task)),
            'reclean' => $this->row($this->find($property, $recleanId)),
        ]]);
    }

    /**
     * A supervisor gives a task to a named housekeeper, or back to the pool with null.
     */
    public function assign(Request $request, Property $property, int $task): JsonResponse
    {
        $this->requireSupervisor($request, 'assign tasks');
        $validated = $request->validate(['assigned_to_user_id' => ['present', 'nullable', 'integer']]);

        $record = $this->find($property, $task);
        $this->requireOpen($record);

        $userId = $validated['assigned_to_user_id'];
        $name = $userId === null ? null : $this->requireHousekeeper($property, (int) $userId)->name;

        $this->update($record, [
            'assigned_to_user_id' => $userId,
            'assignment_status' => $userId === null ? 'Unassigned' : 'Assigned',
        ]);
        $this->audit->record('housekeeping.task_assigned', null, ['task' => $record->code, 'room' => $record->room_number, 'to' => $name ?? 'Unassigned'], $property);

        return response()->json(['data' => $this->row($this->find($property, $task))]);
    }

    private function query(Property $property): Builder
    {
        return DB::table('housekeeping_tasks')
            ->join('rooms', 'rooms.id', '=', 'housekeeping_tasks.room_id')
            ->leftJoin('users', 'users.id', '=', 'housekeeping_tasks.assigned_to_user_id')
            ->leftJoin('reservations', 'reservations.id', '=', 'housekeeping_tasks.reservation_id')
            ->where('housekeeping_tasks.property_id', $property->getKey())
            ->select([
                'housekeeping_tasks.*',
                'rooms.room_number', 'rooms.floor', 'rooms.housekeeping_status',
                'users.name as assignee',
                'reservations.guest_name',
            ]);
    }

    private function find(Property $property, int $task): object
    {
        $record = $this->query($property)->where('housekeeping_tasks.id', $task)->first();

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        return $record;
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function update(object $record, array $changes): void
    {
        DB::table('housekeeping_tasks')->where('id', $record->id)->update([...$changes, 'updated_at' => now()]);
    }

    private function requireOpen(object $record): void
    {
        if (! in_array($record->status, Housekeeping::OPEN_STATUSES, true)) {
            throw ValidationException::withMessages(['task' => "{$record->code} is already {$record->status}."]);
        }
    }

    /**
     * The assignee works the task; a supervisor may act for anyone.
     */
    private function requireAssignee(Request $request, object $record): void
    {
        /** @var User $user */
        $user = $request->user();

        if ((int) $record->assigned_to_user_id === $user->getKey() || $user->hasPermission('housekeeping.supervise')) {
            return;
        }

        throw ValidationException::withMessages(['task' => $record->assigned_to_user_id === null
            ? 'Take this room before you start it.'
            : "This room is assigned to {$record->assignee}."]);
    }

    private function requireSupervisor(Request $request, string $action): void
    {
        /** @var User $user */
        $user = $request->user();

        if (! $user->hasPermission('housekeeping.supervise')) {
            abort(Response::HTTP_FORBIDDEN, "Only a housekeeping supervisor can {$action}.");
        }
    }

    private function requireHousekeeper(Property $property, int $userId): User
    {
        $user = User::query()->find($userId);

        $isStaff = $user !== null
            && $user->is_active
            && $user->properties()->whereKey($property->getKey())->exists()
            && $user->hasPermission('housekeeping.update');

        if (! $isStaff) {
            throw ValidationException::withMessages(['assigned_to_user_id' => ($user->name ?? 'This person').' is not housekeeping staff at this property.']);
        }

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(object $row): array
    {
        $open = in_array($row->status, Housekeeping::OPEN_STATUSES, true);

        return [
            'id' => (int) $row->id,
            'code' => (string) $row->code,
            'room_id' => (int) $row->room_id,
            'room_number' => (string) $row->room_number,
            'floor' => $row->floor,
            'room_status' => $row->housekeeping_status,
            'task_type' => (string) $row->task_type,
            'priority' => (string) $row->priority,
            'status' => (string) $row->status,
            'assignment_status' => (string) $row->assignment_status,
            'assigned_to_user_id' => $row->assigned_to_user_id ? (int) $row->assigned_to_user_id : null,
            'assignee' => $row->assignee,
            'guest' => $row->guest_name,
            'notes' => $row->notes,
            'reject_reason' => $row->reject_reason,
            'inspection_result' => $row->inspection_result,
            'fail_reason' => $row->fail_reason,
            'due_by' => Housekeeping::iso($row->due_by),
            'overdue' => $open && $row->due_by !== null && now()->greaterThan($row->due_by),
            'breached' => (bool) $row->breached,
            'completed_on' => Housekeeping::iso($row->completed_on),
            'created_at' => Housekeeping::iso($row->created_at),
        ];
    }
}
