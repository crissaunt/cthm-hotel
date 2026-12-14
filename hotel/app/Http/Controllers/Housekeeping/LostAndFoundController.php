<?php

namespace App\Http\Controllers\Housekeeping;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The lost-and-found register: items found, reported missing or damaged, and what became of them.
 */
class LostAndFoundController extends Controller
{
    private const CONDITIONS = ['Found', 'Missing', 'Damaged'];

    private const STATUSES = ['In Storage', 'Returned', 'Disposed'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly BusinessDate $businessDate,
    ) {}

    public function index(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'condition' => ['nullable', Rule::in(self::CONDITIONS)],
        ]);

        $query = $this->query($property)
            ->when($validated['status'] ?? null, fn ($q, $status) => $q->where('lost_and_found_items.status', $status))
            ->when($validated['condition'] ?? null, fn ($q, $condition) => $q->where('lost_and_found_items.condition', $condition))
            ->orderByDesc('lost_and_found_items.found_on')
            ->orderByDesc('lost_and_found_items.id')
            ->limit(300);

        return response()->json(['data' => $query->get()->map(fn (object $row): array => $this->row($row))->values()]);
    }

    /**
     * Logs an item as In Storage, dated today's business date and in the name of whoever logged it.
     */
    public function store(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'item_description' => ['required', 'string', 'max:255'],
            'condition' => ['required', Rule::in(self::CONDITIONS)],
            'found_in_room_id' => ['nullable', 'integer', Rule::exists('rooms', 'id')->where('property_id', $property->getKey())],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $id = DB::table('lost_and_found_items')->insertGetId([
            'code' => 'LF-TMP-'.str()->uuid(),
            'property_id' => $property->getKey(),
            'item_description' => $validated['item_description'],
            'condition' => $validated['condition'],
            'found_in_room_id' => $validated['found_in_room_id'] ?? null,
            'found_on' => $this->businessDate->current($property)->toDateString(),
            'found_by' => $request->user()->name,
            'status' => 'In Storage',
            'notes' => $validated['notes'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $code = 'LF-'.str_pad((string) $id, 5, '0', STR_PAD_LEFT);
        DB::table('lost_and_found_items')->where('id', $id)->update(['code' => $code]);

        $this->audit->record('lost_and_found.logged', null, ['item' => $code, 'condition' => $validated['condition']], $property);

        return response()->json(['data' => $this->row($this->find($property, $id))], Response::HTTP_CREATED);
    }

    /**
     * Records what happened to an item: returned to a guest, or disposed of.
     */
    public function update(Request $request, Property $property, int $item): JsonResponse
    {
        $record = $this->find($property, $item);

        $validated = $request->validate([
            'status' => ['required', Rule::in(self::STATUSES)],
            'returned_to' => ['nullable', 'required_if:status,Returned', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $returned = $validated['status'] === 'Returned';
        $notes = trim(implode("\n", array_filter([
            $record->notes,
            $returned ? 'Returned to '.$validated['returned_to'].'.' : null,
            $validated['notes'] ?? null,
        ])));

        DB::table('lost_and_found_items')->where('id', $record->id)->update([
            'status' => $validated['status'],
            'returned_on' => $returned ? $this->businessDate->current($property)->toDateString() : null,
            'notes' => $notes === '' ? null : $notes,
            'updated_at' => now(),
        ]);

        $this->audit->record('lost_and_found.updated', null, ['item' => $record->code, 'from' => $record->status, 'to' => $validated['status']], $property);

        return response()->json(['data' => $this->row($this->find($property, $item))]);
    }

    private function query(Property $property): Builder
    {
        return DB::table('lost_and_found_items')
            ->leftJoin('rooms', 'rooms.id', '=', 'lost_and_found_items.found_in_room_id')
            ->where('lost_and_found_items.property_id', $property->getKey())
            ->select(['lost_and_found_items.*', 'rooms.room_number']);
    }

    private function find(Property $property, int $item): object
    {
        $record = $this->query($property)->where('lost_and_found_items.id', $item)->first();

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        return $record;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'code' => (string) $row->code,
            'item_description' => (string) $row->item_description,
            'condition' => (string) $row->condition,
            'room_id' => $row->found_in_room_id ? (int) $row->found_in_room_id : null,
            'room_number' => $row->room_number,
            'found_on' => substr((string) $row->found_on, 0, 10),
            'found_by' => $row->found_by,
            'status' => (string) $row->status,
            'returned_on' => $row->returned_on ? substr((string) $row->returned_on, 0, 10) : null,
            'notes' => $row->notes,
        ];
    }
}
