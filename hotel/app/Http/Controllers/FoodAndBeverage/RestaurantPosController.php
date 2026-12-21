<?php

namespace App\Http\Controllers\FoodAndBeverage;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use App\Support\Folio\Ledger;
use App\Support\Folio\RoomCharges;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The restaurant point of sale: open a check at an outlet, add menu items, send them to the
 * kitchen (KOT) and settle the check. Lines are copied from the menu, so a bill already running
 * keeps its prices. A line can be changed or removed only until it has gone to the kitchen.
 */
class RestaurantPosController extends Controller
{
    private const SERVICES = ['Dine In', 'Room Service', 'Takeaway', 'Delivery'];

    private const ROOM_CHARGE = 'Charge to room';

    private const PAYMENT_METHODS = ['Cash', 'Card', 'E-Wallet', self::ROOM_CHARGE];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly BusinessDate $businessDate,
        private readonly Ledger $ledger,
    ) {}

    /**
     * The outlets, the menu by category, and the choices the till offers.
     */
    public function menu(Property $property): JsonResponse
    {
        $outlets = DB::table('fb_outlets')
            ->where('property_id', $property->getKey())
            ->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (object $outlet): array => ['id' => (int) $outlet->id, 'name' => (string) $outlet->name])
            ->values();

        $items = DB::table('fb_menu_items')
            ->where('property_id', $property->getKey())
            ->orderBy('name')
            ->get(['id', 'fb_menu_category_id', 'name', 'price', 'image_url', 'is_available'])
            ->groupBy('fb_menu_category_id');

        $categories = DB::table('fb_menu_categories')
            ->where('property_id', $property->getKey())
            ->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (object $category): array => [
                'id' => (int) $category->id,
                'name' => (string) $category->name,
                'items' => ($items->get($category->id) ?? collect())->map(fn (object $item): array => [
                    'id' => (int) $item->id,
                    'name' => (string) $item->name,
                    'price' => (float) $item->price,
                    'image_url' => $item->image_url,
                    'is_available' => (bool) $item->is_available,
                ])->values(),
            ])
            ->values();

        return response()->json(['data' => [
            'outlets' => $outlets,
            'categories' => $categories,
            'services' => self::SERVICES,
            'payment_methods' => self::PAYMENT_METHODS,
            'business_date' => $this->businessDate->current($property)->toDateString(),
        ]]);
    }

    /**
     * The open checks at one outlet, newest first.
     */
    public function checks(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'outlet_id' => ['required', 'integer', Rule::exists('fb_outlets', 'id')->where('property_id', $property->getKey())],
        ]);

        $checks = DB::table('fb_checks')
            ->where('property_id', $property->getKey())
            ->where('fb_outlet_id', $validated['outlet_id'])
            ->where('status', 'Open')
            ->orderByDesc('id')
            ->get();

        return response()->json(['data' => $checks->map(fn (object $check): array => $this->summary($check))->values()]);
    }

    /**
     * Opens a check at an outlet, dated the business date and in the name of the person opening it.
     */
    public function store(Request $request, Property $property): JsonResponse
    {
        return DB::transaction(function () use ($request, $property): JsonResponse {
            $this->businessDate->lockForPosting($property);

            return $this->storeLocked($request, $property);
        });
    }

    private function storeLocked(Request $request, Property $property): JsonResponse
    {
        // A delivery needs someone to call and an address to take the order to.
        $isDelivery = $request->input('service') === 'Delivery';

        $validated = $request->validate([
            'outlet_id' => ['required', 'integer', Rule::exists('fb_outlets', 'id')->where('property_id', $property->getKey())],
            'service' => ['required', Rule::in(self::SERVICES)],
            'table_label' => ['nullable', 'string', 'max:40'],
            'room_number' => ['nullable', 'string', 'max:20', Rule::exists('rooms', 'room_number')->where('property_id', $property->getKey())],
            'guests' => ['nullable', 'integer', 'min:1', 'max:99'],
            'waiter' => ['nullable', 'string', 'max:120'],
            'customer_name' => [$isDelivery ? 'required' : 'nullable', 'string', 'max:120'],
            'customer_phone' => [$isDelivery ? 'required' : 'nullable', 'string', 'max:40'],
            'delivery_address' => [$isDelivery ? 'required' : 'nullable', 'string', 'max:500'],
        ]);

        $id = DB::table('fb_checks')->insertGetId([
            // The column holds 20 characters; this placeholder is replaced by the real code below.
            'code' => 'TMP-'.str()->random(12),
            'property_id' => $property->getKey(),
            'fb_outlet_id' => $validated['outlet_id'],
            'service' => $validated['service'],
            'table_label' => $validated['table_label'] ?? null,
            'room_number' => $validated['room_number'] ?? null,
            'guests' => $validated['guests'] ?? null,
            'waiter' => $validated['waiter'] ?? null,
            'customer_name' => $validated['customer_name'] ?? null,
            'customer_phone' => $validated['customer_phone'] ?? null,
            'delivery_address' => $validated['delivery_address'] ?? null,
            'status' => 'Open',
            'business_date' => $this->businessDate->current($property)->toDateString(),
            'total' => 0,
            'opened_by' => $request->user()->name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('fb_checks')->where('id', $id)->update(['code' => 'CHK-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT)]);

        return response()->json(['data' => $this->detail($property, $id)], Response::HTTP_CREATED);
    }

    /**
     * Lists the room numbers of the property, for room-service checks.
     */
    public function rooms(Property $property): JsonResponse
    {
        $rooms = DB::table('rooms')
            ->where('property_id', $property->getKey())
            ->orderBy('room_number')
            ->pluck('room_number')
            ->values();

        return response()->json(['data' => $rooms]);
    }

    public function show(Property $property, int $check): JsonResponse
    {
        return response()->json(['data' => $this->detail($property, $check)]);
    }

    /**
     * Adds a menu item to an open check. A quantity of an item not yet sent to the kitchen is merged into one line.
     */
    public function addItem(Request $request, Property $property, int $check): JsonResponse
    {
        $record = $this->openCheck($property, $check);

        $validated = $request->validate([
            'menu_item_id' => ['required', 'integer', Rule::exists('fb_menu_items', 'id')->where('property_id', $property->getKey())],
            'quantity' => ['required', 'integer', 'min:1', 'max:99'],
        ]);

        $menuItem = DB::table('fb_menu_items')
            ->where('property_id', $property->getKey())
            ->where('id', $validated['menu_item_id'])
            ->first();
        abort_if($menuItem === null, Response::HTTP_NOT_FOUND);
        abort_unless((bool) $menuItem->is_available, Response::HTTP_UNPROCESSABLE_ENTITY, "{$menuItem->name} is not available.");

        $unsentLine = DB::table('fb_check_items')
            ->where('fb_check_id', $record->id)
            ->where('fb_menu_item_id', $menuItem->id)
            ->whereNull('kot_sent_at')
            ->first();

        if ($unsentLine !== null) {
            DB::table('fb_check_items')->where('id', $unsentLine->id)->update([
                'quantity' => min(99, $unsentLine->quantity + $validated['quantity']),
                'updated_at' => now(),
            ]);
        } else {
            DB::table('fb_check_items')->insert([
                'fb_check_id' => $record->id,
                'fb_menu_item_id' => $menuItem->id,
                'item_name' => $menuItem->name,
                'unit_price' => $menuItem->price,
                'quantity' => $validated['quantity'],
                'kot_sent_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->recalculate($record->id);

        return response()->json(['data' => $this->detail($property, $check)]);
    }

    public function updateItem(Request $request, Property $property, int $check, int $item): JsonResponse
    {
        $record = $this->openCheck($property, $check);
        $line = $this->unsentLine($record->id, $item);

        $validated = $request->validate(['quantity' => ['required', 'integer', 'min:1', 'max:99']]);

        DB::table('fb_check_items')->where('id', $line->id)->update(['quantity' => $validated['quantity'], 'updated_at' => now()]);
        $this->recalculate($record->id);

        return response()->json(['data' => $this->detail($property, $check)]);
    }

    public function removeItem(Property $property, int $check, int $item): JsonResponse
    {
        $record = $this->openCheck($property, $check);
        $line = $this->unsentLine($record->id, $item);

        DB::table('fb_check_items')->where('id', $line->id)->delete();
        $this->recalculate($record->id);

        return response()->json(['data' => $this->detail($property, $check)]);
    }

    /**
     * Sends every line not yet in the kitchen to the kitchen.
     */
    public function sendKot(Request $request, Property $property, int $check): JsonResponse
    {
        $record = $this->openCheck($property, $check);

        $sent = $this->sendPendingLines($record->id);
        abort_if($sent === 0, Response::HTTP_UNPROCESSABLE_ENTITY, 'Nothing new to send to the kitchen.');

        $this->audit->record('fb.kot_sent', null, ['check' => $record->code, 'lines' => $sent], $property, $request->user());

        return response()->json(['data' => $this->detail($property, $check)]);
    }

    /**
     * Settles and closes an open check. Any lines not yet in the kitchen go with it.
     */
    public function settle(Request $request, Property $property, int $check): JsonResponse
    {
        return DB::transaction(function () use ($request, $property, $check): JsonResponse {
            // Shared lock first, so the check is read and posted under the same date the audit sees.
            $this->businessDate->lockForPosting($property);

            return $this->settleLocked($request, $property, $check);
        });
    }

    /**
     * Voids an open check that has no lines, so it no longer blocks the night audit. A check with lines must be settled.
     */
    public function void(Request $request, Property $property, int $check): JsonResponse
    {
        return DB::transaction(function () use ($request, $property, $check): JsonResponse {
            // Shared lock first, as for settle, so the void and the audit see the same open checks.
            $this->businessDate->lockForPosting($property);

            $record = $this->openCheck($property, $check);

            $hasLines = DB::table('fb_check_items')->where('fb_check_id', $record->id)->exists();
            abort_if($hasLines, Response::HTTP_UNPROCESSABLE_ENTITY, 'This check has items, so it must be settled, not voided.');

            DB::table('fb_checks')->where('id', $record->id)->update([
                'status' => 'Voided',
                'updated_at' => now(),
            ]);

            $this->audit->record('fb.check_voided', null, ['check' => $record->code], $property, $request->user());

            return response()->json(['data' => $this->detail($property, $check)]);
        });
    }

    private function settleLocked(Request $request, Property $property, int $check): JsonResponse
    {
        $record = $this->openCheck($property, $check);

        $validated = $request->validate(['payment_method' => ['required', Rule::in(self::PAYMENT_METHODS)]]);
        $isRoomCharge = $validated['payment_method'] === self::ROOM_CHARGE;

        $hasLines = DB::table('fb_check_items')->where('fb_check_id', $record->id)->exists();
        abort_unless($hasLines, Response::HTTP_UNPROCESSABLE_ENTITY, 'Add at least one item before settling.');

        // The folio is found before anything changes, so a room with no checked-in guest refuses the whole settle.
        $folio = $isRoomCharge ? $this->openFolioForRoom($property, $record->room_number) : null;

        $userId = $request->user()?->getKey();

        DB::transaction(function () use ($record, $property, $validated, $folio, $userId): void {
            $this->sendPendingLines($record->id);
            $this->recalculate($record->id);

            $total = (float) DB::table('fb_checks')->where('id', $record->id)->value('total');

            DB::table('fb_checks')->where('id', $record->id)->update([
                'status' => 'Settled',
                'payment_method' => $validated['payment_method'],
                'folio_id' => $folio?->id,
                'settled_at' => now(),
                'updated_at' => now(),
            ]);

            if ($folio !== null) {
                $this->postRoomCharge($property, $record, $total, $folio, $userId);
            }
        });

        $total = (float) DB::table('fb_checks')->where('id', $record->id)->value('total');
        $this->audit->record('fb.check_settled', null, [
            'check' => $record->code,
            'payment_method' => $validated['payment_method'],
            'total' => $total,
            'folio' => $folio?->code,
        ], $property, $request->user());

        return response()->json(['data' => $this->detail($property, $check)]);
    }

    /**
     * The open folio of the guest checked into the room, for a check charged to the room.
     */
    private function openFolioForRoom(Property $property, ?string $roomNumber): object
    {
        abort_if($roomNumber === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'Choose the room this check is charged to.');

        $folio = DB::table('folios')
            ->join('reservations', 'reservations.id', '=', 'folios.reservation_id')
            ->join('rooms', 'rooms.id', '=', 'reservations.room_id')
            ->where('folios.property_id', $property->getKey())
            ->where('rooms.property_id', $property->getKey())
            ->where('rooms.room_number', $roomNumber)
            ->where('reservations.status', 'Checked In')
            ->where('folios.status', 'Open')
            ->first(['folios.id', 'folios.code', 'folios.reservation_id']);

        abort_if($folio === null, Response::HTTP_UNPROCESSABLE_ENTITY, "No guest is checked in to room {$roomNumber} with an open folio.");
        RoomCharges::assertAllowed($folio, 'Food & Beverage');

        return $folio;
    }

    /**
     * Posts the check total to the guest folio as one food and beverage charge. The VAT comes from the hotel's
     * Food & Beverage transaction code, the same as a charge posted at the front desk.
     */
    private function postRoomCharge(Property $property, object $check, float $total, object $folio, ?int $userId): void
    {
        $this->ledger->postCharge($property, $this->ledger->lockOpenFolio($property, (int) $folio->id), 'Food & Beverage', "Restaurant POS {$check->code}", Money::cents($total), [
            'idempotency_key' => "fb-check:{$check->id}",
            'user_id' => $userId,
        ]);
    }

    private function openCheck(Property $property, int $check): object
    {
        $record = DB::table('fb_checks')->where('property_id', $property->getKey())->where('id', $check)->first();
        abort_if($record === null, Response::HTTP_NOT_FOUND);
        abort_unless($record->status === 'Open', Response::HTTP_UNPROCESSABLE_ENTITY, 'This check is already settled.');

        return $record;
    }

    private function unsentLine(int $checkId, int $item): object
    {
        $line = DB::table('fb_check_items')->where('fb_check_id', $checkId)->where('id', $item)->first();
        abort_if($line === null, Response::HTTP_NOT_FOUND);
        abort_unless($line->kot_sent_at === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'This item has already gone to the kitchen.');

        return $line;
    }

    /**
     * Marks every unsent line as sent to the kitchen and returns how many there were.
     */
    private function sendPendingLines(int $checkId): int
    {
        return DB::table('fb_check_items')
            ->where('fb_check_id', $checkId)
            ->whereNull('kot_sent_at')
            ->update(['kot_sent_at' => now(), 'updated_at' => now()]);
    }

    private function recalculate(int $checkId): void
    {
        $total = (float) DB::table('fb_check_items')
            ->where('fb_check_id', $checkId)
            ->selectRaw('coalesce(sum(unit_price * quantity), 0) as total')
            ->value('total');

        DB::table('fb_checks')->where('id', $checkId)->update(['total' => $total, 'updated_at' => now()]);
    }

    /**
     * @return array{id: int, code: string, service: string, table_label: ?string, room_number: ?string, guests: ?int, waiter: ?string, customer_name: ?string, customer_phone: ?string, delivery_address: ?string, status: string, business_date: string, total: float, payment_method: ?string, opened_by: string, settled_at: ?string, outlet: array{id: int, name: string}, items: list<array<string, mixed>>}
     */
    private function detail(Property $property, int $check): array
    {
        $record = DB::table('fb_checks')
            ->join('fb_outlets', 'fb_outlets.id', '=', 'fb_checks.fb_outlet_id')
            ->where('fb_checks.property_id', $property->getKey())
            ->where('fb_checks.id', $check)
            ->first(['fb_checks.*', 'fb_outlets.name as outlet_name']);
        abort_if($record === null, Response::HTTP_NOT_FOUND);

        $items = DB::table('fb_check_items')
            ->where('fb_check_id', $check)
            ->orderBy('id')
            ->get()
            ->map(fn (object $line): array => [
                'id' => (int) $line->id,
                'menu_item_id' => (int) $line->fb_menu_item_id,
                'name' => (string) $line->item_name,
                'unit_price' => (float) $line->unit_price,
                'quantity' => (int) $line->quantity,
                'line_total' => round((float) $line->unit_price * (int) $line->quantity, 2),
                'sent_to_kitchen' => $line->kot_sent_at !== null,
            ])
            ->values();

        return [
            ...$this->summary($record),
            'outlet' => ['id' => (int) $record->fb_outlet_id, 'name' => (string) $record->outlet_name],
            'items' => $items->all(),
        ];
    }

    /**
     * @return array{id: int, code: string, service: string, table_label: ?string, room_number: ?string, guests: ?int, waiter: ?string, customer_name: ?string, customer_phone: ?string, delivery_address: ?string, status: string, business_date: string, total: float, payment_method: ?string, opened_by: string, settled_at: ?string}
     */
    private function summary(object $check): array
    {
        return [
            'id' => (int) $check->id,
            'code' => (string) $check->code,
            'service' => (string) $check->service,
            'table_label' => $check->table_label,
            'room_number' => $check->room_number,
            'guests' => $check->guests === null ? null : (int) $check->guests,
            'waiter' => $check->waiter,
            'customer_name' => $check->customer_name,
            'customer_phone' => $check->customer_phone,
            'delivery_address' => $check->delivery_address,
            'status' => (string) $check->status,
            'business_date' => (string) $check->business_date,
            'total' => (float) $check->total,
            'payment_method' => $check->payment_method,
            'opened_by' => (string) $check->opened_by,
            'settled_at' => $check->settled_at,
        ];
    }
}
