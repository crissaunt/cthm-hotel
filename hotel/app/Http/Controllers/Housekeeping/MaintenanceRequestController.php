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
 * Maintenance requests raised by housekeeping: service tickets in the Maintenance category.
 * A request can take its room out of order, which needs housekeeping.supervise.
 */
class MaintenanceRequestController extends Controller
{
    private const STATUSES = ['Open', 'In Progress', 'Resolved', 'Closed', 'Cancelled'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate(['status' => ['nullable', 'in:open,closed,all']]);

        $query = $this->query($property);

        match ($validated['status'] ?? 'open') {
            'open' => $query->whereIn('service_tickets.status', ['Open', 'In Progress']),
            'closed' => $query->whereIn('service_tickets.status', ['Resolved', 'Closed', 'Cancelled']),
            'all' => $query,
        };

        $rows = $query
            ->orderByRaw("case service_tickets.priority when 'Urgent' then 0 when 'High' then 1 when 'Medium' then 2 else 3 end")
            ->orderByDesc('service_tickets.id')
            ->limit(300)
            ->get()
            ->map(fn (object $row): array => $this->row($row))
            ->values();

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'room_id' => ['nullable', 'integer', Rule::exists('rooms', 'id')->where('property_id', $property->getKey())],
            'priority' => ['required', Rule::in(Housekeeping::PRIORITIES)],
            'description' => ['nullable', 'string', 'max:2000'],
            'out_of_order' => ['boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $outOfOrder = (bool) ($validated['out_of_order'] ?? false);

        if ($outOfOrder) {
            if (! $user->hasPermission('housekeeping.supervise')) {
                abort(Response::HTTP_FORBIDDEN, 'Only a housekeeping supervisor can set a room to Out of Order.');
            }

            if (empty($validated['room_id'])) {
                throw ValidationException::withMessages(['room_id' => 'Pick the room to take out of order.']);
            }

            if (DB::table('reservations')->where('room_id', $validated['room_id'])->where('status', 'Checked In')->exists()) {
                throw ValidationException::withMessages(['out_of_order' => 'A guest is in this room.']);
            }
        }

        $id = DB::transaction(function () use ($validated, $property, $user, $outOfOrder): int {
            $id = DB::table('service_tickets')->insertGetId([
                'code' => 'TKT-TMP-'.str()->uuid(),
                'property_id' => $property->getKey(),
                'subject' => $validated['subject'],
                'category' => 'Maintenance',
                'priority' => $validated['priority'],
                'status' => 'Open',
                'source' => 'Manual',
                'room_id' => $validated['room_id'] ?? null,
                'description' => $validated['description'] ?? null,
                'due_by' => Housekeeping::dueBy($validated['priority']),
                'assigned_by_id' => $user->getKey(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('service_tickets')->where('id', $id)->update(['code' => 'TKT-'.str_pad((string) $id, 5, '0', STR_PAD_LEFT)]);

            if ($outOfOrder) {
                DB::table('rooms')->where('id', $validated['room_id'])->update(['housekeeping_status' => 'Out of Order', 'updated_at' => now()]);
            }

            return $id;
        });

        $ticket = $this->find($property, $id);
        $this->audit->record('maintenance.requested', null, array_filter([
            'ticket' => $ticket->code,
            'room' => $ticket->room_number,
            'out_of_order' => $outOfOrder ?: null,
        ]), $property);

        return response()->json(['data' => $this->row($ticket)], Response::HTTP_CREATED);
    }

    /**
     * Moves a request along: In Progress, Resolved (with what was done), Closed or Cancelled.
     */
    public function update(Request $request, Property $property, int $ticket): JsonResponse
    {
        $record = $this->find($property, $ticket);

        $validated = $request->validate([
            'status' => ['required', Rule::in(self::STATUSES)],
            'resolution_note' => ['nullable', 'required_if:status,Resolved', 'string', 'max:2000'],
        ]);

        $resolved = in_array($validated['status'], ['Resolved', 'Closed'], true);

        DB::table('service_tickets')->where('id', $record->id)->update([
            'status' => $validated['status'],
            'resolution_note' => $validated['resolution_note'] ?? $record->resolution_note,
            'resolved_on' => $resolved ? ($record->resolved_on ?? now()) : null,
            'resolved_by_id' => $resolved ? $request->user()->getKey() : null,
            'first_response_at' => $record->first_response_at ?? now(),
            'updated_at' => now(),
        ]);

        $this->audit->record('maintenance.updated', null, ['ticket' => $record->code, 'from' => $record->status, 'to' => $validated['status']], $property);

        return response()->json(['data' => $this->row($this->find($property, $ticket))]);
    }

    private function query(Property $property): Builder
    {
        return DB::table('service_tickets')
            ->leftJoin('rooms', 'rooms.id', '=', 'service_tickets.room_id')
            ->leftJoin('users as reporters', 'reporters.id', '=', 'service_tickets.assigned_by_id')
            ->where('service_tickets.property_id', $property->getKey())
            ->where('service_tickets.category', 'Maintenance')
            ->select(['service_tickets.*', 'rooms.room_number', 'rooms.housekeeping_status', 'reporters.name as reported_by']);
    }

    private function find(Property $property, int $ticket): object
    {
        $record = $this->query($property)->where('service_tickets.id', $ticket)->first();

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        return $record;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(object $row): array
    {
        $open = in_array($row->status, ['Open', 'In Progress'], true);

        return [
            'id' => (int) $row->id,
            'code' => (string) $row->code,
            'subject' => (string) $row->subject,
            'description' => $row->description,
            'priority' => (string) $row->priority,
            'status' => (string) $row->status,
            'room_id' => $row->room_id ? (int) $row->room_id : null,
            'room_number' => $row->room_number,
            'room_status' => $row->housekeeping_status,
            'reported_by' => $row->reported_by,
            'resolution_note' => $row->resolution_note,
            'overdue' => $open && $row->due_by !== null && now()->greaterThan($row->due_by),
            'created_at' => Housekeeping::iso($row->created_at),
            'resolved_on' => Housekeeping::iso($row->resolved_on),
        ];
    }
}
