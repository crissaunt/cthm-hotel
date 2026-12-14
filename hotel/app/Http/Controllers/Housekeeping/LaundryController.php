<?php

namespace App\Http\Controllers\Housekeeping;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\RoomOccupancy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Guest and house laundry: a pickup request or a collection, the order through processing and
 * return, and the price menu it is priced from.
 *
 * Status flow: Requested -> Collected -> In Process -> Ready -> Delivered. Cancelled ends an open order.
 * Advancing moves an order one step. Delivering records what came back, from any step once it is out.
 */
class LaundryController extends Controller
{
    private const ORDER_TYPES = ['Guest', 'House'];

    private const SERVICES = ['Wash & Iron', 'Dry Clean', 'Iron Only'];

    private const NEXT_STATUS = [
        'Requested' => 'Collected',
        'Collected' => 'In Process',
        'In Process' => 'Ready',
    ];

    private const IN_HAND = ['Collected', 'In Process', 'Ready'];

    private const CANCELLABLE = ['Requested', 'Collected', 'In Process', 'Ready'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * The board: open pickup requests, orders out with the laundry, and the latest finished or cancelled orders.
     */
    public function index(Property $property): JsonResponse
    {
        $orders = DB::table('laundry_orders')
            ->leftJoin('rooms', 'rooms.id', '=', 'laundry_orders.room_id')
            ->where('laundry_orders.property_id', $property->getKey())
            ->select(['laundry_orders.*', 'rooms.room_number'])
            ->orderByDesc('laundry_orders.id')
            ->limit(300)
            ->get();

        $items = DB::table('laundry_order_items')
            ->whereIn('laundry_order_id', $orders->pluck('id'))
            ->orderBy('idx')
            ->get()
            ->groupBy('laundry_order_id');

        $rows = $orders->map(fn (object $order): array => $this->row($order, $items->get($order->id, collect())));

        return response()->json(['data' => [
            'requests' => $rows->where('status', 'Requested')->values(),
            'in_hand' => $rows->whereIn('status', self::IN_HAND)->values(),
            'recent' => $rows->whereIn('status', ['Delivered', 'Cancelled'])->take(20)->values(),
        ]]);
    }

    /**
     * Logs a pickup request. When collect_now is set, the laundry is taken away at once.
     */
    public function store(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'order_type' => ['required', Rule::in(self::ORDER_TYPES)],
            'room_id' => ['nullable', 'integer', Rule::exists('rooms', 'id')->where('property_id', $property->getKey())],
            'house_label' => ['nullable', 'string', 'max:140'],
            'guest_name' => ['nullable', 'string', 'max:255'],
            'express' => ['boolean'],
            'complimentary' => ['boolean'],
            'collect_now' => ['boolean'],
            'ready_by' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.item_name' => ['required', 'string', 'max:255'],
            'items.*.service_type' => ['required', Rule::in(self::SERVICES)],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:999'],
        ]);

        if ($validated['order_type'] === 'Guest' && empty($validated['room_id'])) {
            throw ValidationException::withMessages(['room_id' => 'Choose the guest room for this laundry.']);
        }
        if ($validated['order_type'] === 'Guest' && RoomOccupancy::occupiedRooms([$validated['room_id']])->isEmpty()) {
            throw ValidationException::withMessages(['room_id' => 'Guest laundry needs a guest checked in to that room.']);
        }
        if ($validated['order_type'] === 'House' && empty($validated['house_label'])) {
            throw ValidationException::withMessages(['house_label' => 'Say which house laundry this is, such as Linen or Towels.']);
        }

        $express = (bool) ($validated['express'] ?? false);
        $complimentary = (bool) ($validated['complimentary'] ?? false);
        $priced = $this->price($property, $validated['items'], $express);
        $total = $complimentary ? 0.0 : round($priced->sum('amount'), 2);
        $collected = (bool) ($validated['collect_now'] ?? false);

        $orderId = DB::table('laundry_orders')->insertGetId([
            'code' => 'pending-'.str()->uuid(),
            'property_id' => $property->getKey(),
            'order_type' => $validated['order_type'],
            'room_id' => $validated['order_type'] === 'Guest' ? $validated['room_id'] : null,
            'house_label' => $validated['order_type'] === 'House' ? $validated['house_label'] : null,
            'guest_name' => $validated['guest_name'] ?? null,
            'status' => $collected ? 'Collected' : 'Requested',
            'express' => $express,
            'complimentary' => $complimentary,
            'notes' => $validated['notes'] ?? null,
            'total' => $total,
            'ready_by' => $validated['ready_by'] ?? null,
            'collected_by_id' => $collected ? $request->user()->getKey() : null,
            'collected_at' => $collected ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('laundry_orders')->where('id', $orderId)->update([
            'code' => 'LND-'.now()->format('Y').'-'.str_pad((string) $orderId, 5, '0', STR_PAD_LEFT),
        ]);

        DB::table('laundry_order_items')->insert($priced->map(fn (array $item): array => $item + [
            'laundry_order_id' => $orderId,
            'created_at' => now(),
            'updated_at' => now(),
        ])->all());

        $order = $this->find($property, $orderId);
        $this->audit->record('laundry.logged', null, ['order' => $order->code, 'status' => $order->status, 'total' => $total], $property);

        return response()->json(['data' => $this->row($order, $this->itemsOf($orderId))], Response::HTTP_CREATED);
    }

    /**
     * Moves an order one step: Collect, Start processing, Mark ready.
     */
    public function advance(Request $request, Property $property, int $order): JsonResponse
    {
        $record = $this->find($property, $order);
        $next = self::NEXT_STATUS[$record->status] ?? null;

        abort_if($next === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'This order cannot move on from '.$record->status.'.');

        $changes = ['status' => $next, 'updated_at' => now()];
        if ($next === 'Collected') {
            $changes += ['collected_by_id' => $request->user()->getKey(), 'collected_at' => now()];
        }

        DB::table('laundry_orders')->where('id', $record->id)->update($changes);

        $this->audit->record('laundry.advanced', null, ['order' => $record->code, 'from' => $record->status, 'to' => $next], $property);

        return response()->json(['data' => $this->row($this->find($property, $order), $this->itemsOf($order))]);
    }

    /**
     * Return & deliver: records how many pieces came back for each item and marks the order Delivered.
     * Anything short is written to the order as a shortage note.
     */
    public function deliver(Request $request, Property $property, int $order): JsonResponse
    {
        $record = $this->find($property, $order);

        abort_unless(in_array($record->status, self::IN_HAND, true), Response::HTTP_UNPROCESSABLE_ENTITY, 'Only laundry that is out can be returned.');

        $validated = $request->validate([
            'returned' => ['required', 'array', 'min:1'],
            'returned.*.item_id' => ['required', 'integer'],
            'returned.*.returned_qty' => ['required', 'integer', 'min:0'],
        ]);

        $returned = collect($validated['returned'])->keyBy('item_id');
        $lines = [];

        foreach ($this->itemsOf($record->id) as $item) {
            $returnedQty = (int) ($returned->get($item->id)['returned_qty'] ?? $item->qty);

            abort_if($returnedQty > (int) $item->qty, Response::HTTP_UNPROCESSABLE_ENTITY, $item->item_name.' cannot return more than was sent.');

            DB::table('laundry_order_items')->where('id', $item->id)->update(['returned_qty' => $returnedQty, 'updated_at' => now()]);

            if ($returnedQty < (int) $item->qty) {
                $lines[] = $item->item_name.': '.$returnedQty.' of '.$item->qty.' back';
            }
        }

        $shortage = $lines === [] ? null : implode('; ', $lines);

        DB::table('laundry_orders')->where('id', $record->id)->update([
            'status' => 'Delivered',
            'delivered_by_id' => $request->user()->getKey(),
            'delivered_at' => now(),
            'shortage_note' => $shortage,
            'updated_at' => now(),
        ]);

        $this->audit->record('laundry.delivered', null, ['order' => $record->code, 'shortage' => $shortage], $property);

        return response()->json(['data' => $this->row($this->find($property, $order), $this->itemsOf($order))]);
    }

    public function cancel(Request $request, Property $property, int $order): JsonResponse
    {
        $record = $this->find($property, $order);

        abort_unless(in_array($record->status, self::CANCELLABLE, true), Response::HTTP_UNPROCESSABLE_ENTITY, 'Only an open order can be cancelled.');

        DB::table('laundry_orders')->where('id', $record->id)->update(['status' => 'Cancelled', 'updated_at' => now()]);

        $this->audit->record('laundry.cancelled', null, ['order' => $record->code, 'from' => $record->status], $property);

        return response()->json(['data' => $this->row($this->find($property, $order), $this->itemsOf($order))]);
    }

    /**
     * The price menu: one rate per item and service, with an optional express rate.
     */
    public function rates(Property $property): JsonResponse
    {
        $rates = DB::table('laundry_rates')
            ->where('property_id', $property->getKey())
            ->orderBy('item_name')
            ->orderBy('service_type')
            ->get();

        return response()->json(['data' => $rates->map(fn (object $rate): array => $this->rateRow($rate))->values()]);
    }

    public function storeRate(Request $request, Property $property): JsonResponse
    {
        $this->requireSupervisor($request);

        $validated = $this->validateRate($request);

        $exists = DB::table('laundry_rates')
            ->where('property_id', $property->getKey())
            ->where('item_name', $validated['item_name'])
            ->where('service_type', $validated['service_type'])
            ->exists();
        abort_if($exists, Response::HTTP_UNPROCESSABLE_ENTITY, $validated['item_name'].' already has a '.$validated['service_type'].' rate.');

        $id = DB::table('laundry_rates')->insertGetId($validated + [
            'property_id' => $property->getKey(),
            'disabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit->record('laundry.rate_added', null, ['item' => $validated['item_name'], 'service' => $validated['service_type'], 'rate' => $validated['rate']], $property);

        return response()->json(['data' => $this->rateRow($this->findRate($property, $id))], Response::HTTP_CREATED);
    }

    public function updateRate(Request $request, Property $property, int $rate): JsonResponse
    {
        $this->requireSupervisor($request);

        $record = $this->findRate($property, $rate);
        $validated = $request->validate([
            'rate' => ['required', 'numeric', 'min:0', 'max:999999'],
            'express_rate' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'disabled' => ['boolean'],
        ]);

        DB::table('laundry_rates')->where('id', $record->id)->update([
            'rate' => $validated['rate'],
            'express_rate' => $validated['express_rate'] ?? null,
            'disabled' => (bool) ($validated['disabled'] ?? false),
            'updated_at' => now(),
        ]);

        $this->audit->record('laundry.rate_changed', null, ['item' => $record->item_name, 'service' => $record->service_type, 'rate' => $validated['rate']], $property);

        return response()->json(['data' => $this->rateRow($this->findRate($property, $rate))]);
    }

    /**
     * @param  list<array{item_name: string, service_type: string, qty: int}>  $lines
     * @return Collection<int, array<string, mixed>>
     */
    private function price(Property $property, array $lines, bool $express): Collection
    {
        return collect($lines)->values()->map(function (array $line, int $index) use ($property, $express): array {
            $rate = DB::table('laundry_rates')
                ->where('property_id', $property->getKey())
                ->where('item_name', $line['item_name'])
                ->where('service_type', $line['service_type'])
                ->where('disabled', false)
                ->first();

            if ($rate === null) {
                throw ValidationException::withMessages(['items' => $line['item_name'].' has no '.$line['service_type'].' rate on the price menu.']);
            }

            $unit = (float) ($express && $rate->express_rate !== null ? $rate->express_rate : $rate->rate);

            return [
                'idx' => $index,
                'item_name' => $line['item_name'],
                'service_type' => $line['service_type'],
                'qty' => (int) $line['qty'],
                'returned_qty' => null,
                'rate' => $unit,
                'amount' => round($unit * (int) $line['qty'], 2),
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function validateRate(Request $request): array
    {
        return $request->validate([
            'item_name' => ['required', 'string', 'max:255'],
            'service_type' => ['required', Rule::in(self::SERVICES)],
            'rate' => ['required', 'numeric', 'min:0', 'max:999999'],
            'express_rate' => ['nullable', 'numeric', 'min:0', 'max:999999'],
        ]);
    }

    private function requireSupervisor(Request $request): void
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($user->hasPermission('housekeeping.supervise'), Response::HTTP_FORBIDDEN, 'Only a housekeeping supervisor can change the price menu.');
    }

    private function find(Property $property, int $order): object
    {
        $record = DB::table('laundry_orders')
            ->leftJoin('rooms', 'rooms.id', '=', 'laundry_orders.room_id')
            ->where('laundry_orders.property_id', $property->getKey())
            ->where('laundry_orders.id', $order)
            ->select(['laundry_orders.*', 'rooms.room_number'])
            ->first();

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        return $record;
    }

    private function findRate(Property $property, int $rate): object
    {
        $record = DB::table('laundry_rates')->where('property_id', $property->getKey())->where('id', $rate)->first();

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        return $record;
    }

    private function itemsOf(int $orderId): Collection
    {
        return DB::table('laundry_order_items')->where('laundry_order_id', $orderId)->orderBy('idx')->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(object $order, iterable $items): array
    {
        return [
            'id' => (int) $order->id,
            'code' => (string) $order->code,
            'order_type' => (string) $order->order_type,
            'room_id' => $order->room_id ? (int) $order->room_id : null,
            'room_number' => $order->room_number,
            'house_label' => $order->house_label,
            'guest_name' => $order->guest_name,
            'status' => (string) $order->status,
            'express' => (bool) $order->express,
            'complimentary' => (bool) $order->complimentary,
            'notes' => $order->notes,
            'total' => round((float) ($order->total ?? 0), 2),
            'ready_by' => $order->ready_by ? substr((string) $order->ready_by, 0, 16) : null,
            'posted_to_folio' => (bool) $order->posted_to_folio,
            'shortage_note' => $order->shortage_note,
            'created_at' => substr((string) $order->created_at, 0, 16),
            'items' => collect($items)->map(fn (object $item): array => [
                'id' => (int) $item->id,
                'item_name' => (string) $item->item_name,
                'service_type' => $item->service_type,
                'qty' => (int) $item->qty,
                'returned_qty' => $item->returned_qty === null ? null : (int) $item->returned_qty,
                'rate' => round((float) $item->rate, 2),
                'amount' => round((float) $item->amount, 2),
            ])->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rateRow(object $rate): array
    {
        return [
            'id' => (int) $rate->id,
            'item_name' => (string) $rate->item_name,
            'service_type' => (string) $rate->service_type,
            'rate' => round((float) $rate->rate, 2),
            'express_rate' => $rate->express_rate === null ? null : round((float) $rate->express_rate, 2),
            'disabled' => (bool) $rate->disabled,
        ];
    }
}
