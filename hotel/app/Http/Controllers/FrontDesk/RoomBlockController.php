<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use App\Support\RoomAvailability;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Room blocks hold rooms out of sale for house use, VIPs, owners or maintenance. A block covers every night
 * from its first date to its last date, both included. It cannot sit on a live booking or on another active block.
 */
class RoomBlockController extends Controller
{
    private const REASONS = ['House Use', 'VIP Hold', 'Owner', 'Maintenance', 'Other'];

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Blocks for the property, newest first.
     */
    public function index(Property $property): JsonResponse
    {
        $blocks = DB::table('room_blocks')
            ->join('rooms', 'rooms.id', '=', 'room_blocks.room_id')
            ->where('room_blocks.property_id', $property->getKey())
            ->orderByDesc('room_blocks.from_date')
            ->orderBy('rooms.room_number')
            ->get([
                'room_blocks.id',
                'room_blocks.room_id',
                'rooms.room_number',
                'room_blocks.reason',
                'room_blocks.from_date',
                'room_blocks.to_date',
                'room_blocks.block_status',
                'room_blocks.note',
            ]);

        return response()->json(['data' => $blocks->map(fn (object $block): array => $this->present($block))->values()]);
    }

    /**
     * Blocks a room for its nights. Refused when a live booking or another active block holds the room on those nights.
     */
    public function store(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'room_id' => ['required', 'integer'],
            'reason' => ['required', 'string', Rule::in(self::REASONS)],
            'from_date' => ['required', 'date_format:Y-m-d'],
            // A block may have started already, but one that is over would hold nothing.
            'to_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:from_date', 'after_or_equal:'.$this->businessDate->current($property)->toDateString()],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'to_date.after_or_equal' => 'The last night must not be before the first night, or already past.',
        ]);

        $blockId = DB::transaction(function () use ($validated, $property): int {
            // Serialises room changes for this property, as bookings and assignments do.
            $this->businessDate->lockForClose($property);

            $room = DB::table('rooms')
                ->where('property_id', $property->getKey())
                ->where('id', (int) $validated['room_id'])
                ->first(['id', 'room_number']);

            if ($room === null) {
                throw ValidationException::withMessages(['room_id' => 'This room is not in this hotel.']);
            }

            $clashingBlock = DB::table('room_blocks')
                ->where('room_id', $room->id)
                ->where('block_status', 'Active')
                ->where('from_date', '<=', $validated['to_date'])
                ->where('to_date', '>=', $validated['from_date'])
                ->exists();

            if ($clashingBlock) {
                throw ValidationException::withMessages(['room_id' => "Room {$room->room_number} is already blocked on those dates."]);
            }

            $booking = DB::table('reservations')
                ->where('room_id', $room->id)
                ->whereNotIn('status', RoomAvailability::NOT_HOLDING)
                ->where('check_in_date', '<=', $validated['to_date'])
                ->where('check_out_date', '>', $validated['from_date'])
                ->first(['code']);

            if ($booking !== null) {
                throw ValidationException::withMessages(['room_id' => "Room {$room->room_number} has booking {$booking->code} on those dates. Move that guest first."]);
            }

            $id = DB::table('room_blocks')->insertGetId([
                'property_id' => $property->getKey(),
                'room_id' => $room->id,
                'reason' => $validated['reason'],
                'from_date' => $validated['from_date'],
                'to_date' => $validated['to_date'],
                'block_status' => 'Active',
                'note' => $validated['note'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->audit->record('room_block.created', null, [
                'room' => $room->room_number,
                'reason' => $validated['reason'],
                'from' => $validated['from_date'],
                'to' => $validated['to_date'],
            ], $property);

            return (int) $id;
        });

        return response()->json(['data' => $this->present($this->find($property, $blockId))], Response::HTTP_CREATED);
    }

    /**
     * Ends a block early. The room can be sold for those nights again straight away.
     */
    public function release(Request $request, Property $property, int $block): JsonResponse
    {
        $record = $this->find($property, $block);

        if ($record->block_status !== 'Active') {
            throw ValidationException::withMessages(['block_status' => 'This block is already released.']);
        }

        DB::table('room_blocks')->where('id', $block)->update([
            'block_status' => 'Released',
            'released_by_id' => $request->user()?->getKey(),
            'released_on' => now(),
            'updated_at' => now(),
        ]);

        $this->audit->record('room_block.released', null, ['room' => $record->room_number], $property);

        return response()->json(['data' => $this->present($this->find($property, $block))]);
    }

    private function find(Property $property, int $block): object
    {
        $record = DB::table('room_blocks')
            ->join('rooms', 'rooms.id', '=', 'room_blocks.room_id')
            ->where('room_blocks.property_id', $property->getKey())
            ->where('room_blocks.id', $block)
            ->first([
                'room_blocks.id',
                'room_blocks.room_id',
                'rooms.room_number',
                'room_blocks.reason',
                'room_blocks.from_date',
                'room_blocks.to_date',
                'room_blocks.block_status',
                'room_blocks.note',
            ]);

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        return $record;
    }

    /**
     * @return array{id: int, room_id: int, room: string, reason: string, from: string, to: string, status: string, note: ?string}
     */
    private function present(object $block): array
    {
        return [
            'id' => (int) $block->id,
            'room_id' => (int) $block->room_id,
            'room' => (string) $block->room_number,
            'reason' => (string) $block->reason,
            'from' => (string) $block->from_date,
            'to' => (string) $block->to_date,
            'status' => (string) $block->block_status,
            'note' => $block->note,
        ];
    }
}
