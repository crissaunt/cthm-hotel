<?php

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\RoomType;
use App\Support\Folio\Folios;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;
use Tests\Support\Finance;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-12']);

    $this->cashier = Access::userWith(['fb.view']);
    $this->cashier->properties()->attach($this->hotel);
    Sanctum::actingAs($this->cashier);

    $this->outletId = posOutlet($this->hotel->id, 'Poolside Bar');
    $categoryId = posCategory($this->hotel->id, 'Beverages');
    $this->beerId = posMenuItem($this->hotel->id, $categoryId, 'Kingfisher Beer', 350);
    $this->coffeeId = posMenuItem($this->hotel->id, $categoryId, 'Cold Coffee', 180);
    $this->soldOutId = posMenuItem($this->hotel->id, $categoryId, 'Mango Lassi', 150, available: false);

    $this->base = "/api/properties/{$this->hotel->id}/fb/pos";
});

function posOutlet(int $propertyId, string $name): int
{
    return DB::table('fb_outlets')->insertGetId([
        'property_id' => $propertyId,
        'name' => $name,
        'sort_order' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function posCategory(int $propertyId, string $name): int
{
    return DB::table('fb_menu_categories')->insertGetId([
        'property_id' => $propertyId,
        'name' => $name,
        'sort_order' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function posMenuItem(int $propertyId, int $categoryId, string $name, float $price, bool $available = true): int
{
    return DB::table('fb_menu_items')->insertGetId([
        'property_id' => $propertyId,
        'fb_menu_category_id' => $categoryId,
        'name' => $name,
        'price' => $price,
        'is_available' => $available,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * Opens a dine-in check at the test outlet and returns its id.
 */
function posOpenCheck(string $base, int $outletId): int
{
    return test()->postJson("{$base}/checks", ['outlet_id' => $outletId, 'service' => 'Dine In', 'table_label' => 'T4', 'guests' => 2])
        ->assertCreated()
        ->json('data.id');
}

it('returns the outlets, the menu by category and the till choices', function () {
    $this->getJson("{$this->base}/menu")
        ->assertOk()
        ->assertJsonPath('data.outlets.0.name', 'Poolside Bar')
        ->assertJsonPath('data.categories.0.name', 'Beverages')
        ->assertJsonPath('data.categories.0.items.0.name', 'Cold Coffee')
        ->assertJsonPath('data.categories.0.items.0.price', 180)
        ->assertJsonPath('data.categories.0.items.2.is_available', false)
        ->assertJsonPath('data.services.0', 'Dine In')
        ->assertJsonPath('data.business_date', '2026-12-12');
});

it('refuses the point of sale to a user without fb.view', function () {
    $outsider = Access::userWith(['housekeeping.view']);
    $outsider->properties()->attach($this->hotel);
    Sanctum::actingAs($outsider);

    $this->getJson("{$this->base}/menu")->assertForbidden();
});

it('refuses the point of sale for a hotel the user is not attached to', function () {
    $otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Davao Inn', 'short_code' => 'DVO']));

    $this->getJson("/api/properties/{$otherHotel->id}/fb/pos/menu")->assertForbidden();
});

it('opens a check dated the business date and in the opener\'s name', function () {
    $response = $this->postJson("{$this->base}/checks", [
        'outlet_id' => $this->outletId,
        'service' => 'Dine In',
        'table_label' => 'T4',
        'guests' => 2,
    ])->assertCreated();

    expect($response->json('data.code'))->toStartWith('CHK-')
        ->and($response->json('data.status'))->toBe('Open')
        ->and($response->json('data.business_date'))->toBe('2026-12-12')
        ->and($response->json('data.opened_by'))->toBe($this->cashier->name)
        ->and($response->json('data.total'))->toEqual(0);
});

it('rejects a check for an unknown service', function () {
    $this->postJson("{$this->base}/checks", ['outlet_id' => $this->outletId, 'service' => 'Drive Thru'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('service');
});

it('stores the customer of a takeaway check', function () {
    $this->postJson("{$this->base}/checks", [
        'outlet_id' => $this->outletId,
        'service' => 'Takeaway',
        'customer_name' => 'Maria Santos',
        'customer_phone' => '0917 000 1234',
    ])
        ->assertCreated()
        ->assertJsonPath('data.customer_name', 'Maria Santos')
        ->assertJsonPath('data.customer_phone', '0917 000 1234')
        ->assertJsonPath('data.delivery_address', null);

    $this->assertDatabaseHas('fb_checks', ['service' => 'Takeaway', 'customer_name' => 'Maria Santos']);
});

it('stores the address a delivery goes to', function () {
    $this->postJson("{$this->base}/checks", [
        'outlet_id' => $this->outletId,
        'service' => 'Delivery',
        'customer_name' => 'Maria Santos',
        'customer_phone' => '0917 000 1234',
        'delivery_address' => 'Unit 4B, Mabini Street, Tagbilaran',
    ])
        ->assertCreated()
        ->assertJsonPath('data.delivery_address', 'Unit 4B, Mabini Street, Tagbilaran');

    $this->assertDatabaseHas('fb_checks', ['service' => 'Delivery', 'delivery_address' => 'Unit 4B, Mabini Street, Tagbilaran']);
});

it('requires the name, phone and address of a delivery', function () {
    $this->postJson("{$this->base}/checks", ['outlet_id' => $this->outletId, 'service' => 'Delivery'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['customer_name', 'customer_phone', 'delivery_address']);
});

it('does not require a customer for a takeaway check', function () {
    $this->postJson("{$this->base}/checks", ['outlet_id' => $this->outletId, 'service' => 'Takeaway'])
        ->assertCreated();
});

it('copies the menu price onto the line and keeps the running total', function () {
    $checkId = posOpenCheck($this->base, $this->outletId);

    $this->postJson("{$this->base}/checks/{$checkId}/items", ['menu_item_id' => $this->beerId, 'quantity' => 2])
        ->assertOk()
        ->assertJsonPath('data.total', 700)
        ->assertJsonPath('data.items.0.name', 'Kingfisher Beer')
        ->assertJsonPath('data.items.0.unit_price', 350)
        ->assertJsonPath('data.items.0.line_total', 700)
        ->assertJsonPath('data.items.0.sent_to_kitchen', false);
});

it('merges a repeat of an item not yet sent to the kitchen into one line', function () {
    $checkId = posOpenCheck($this->base, $this->outletId);

    $this->postJson("{$this->base}/checks/{$checkId}/items", ['menu_item_id' => $this->beerId, 'quantity' => 1]);
    $this->postJson("{$this->base}/checks/{$checkId}/items", ['menu_item_id' => $this->beerId, 'quantity' => 2])
        ->assertJsonCount(1, 'data.items')
        ->assertJsonPath('data.items.0.quantity', 3)
        ->assertJsonPath('data.total', 1050);
});

it('will not add an item that is not available', function () {
    $checkId = posOpenCheck($this->base, $this->outletId);

    $this->postJson("{$this->base}/checks/{$checkId}/items", ['menu_item_id' => $this->soldOutId, 'quantity' => 1])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Mango Lassi is not available.');
});

it('changes and removes a line that has not gone to the kitchen', function () {
    $checkId = posOpenCheck($this->base, $this->outletId);
    $lineId = $this->postJson("{$this->base}/checks/{$checkId}/items", ['menu_item_id' => $this->coffeeId, 'quantity' => 1])
        ->json('data.items.0.id');

    $this->patchJson("{$this->base}/checks/{$checkId}/items/{$lineId}", ['quantity' => 3])
        ->assertOk()
        ->assertJsonPath('data.total', 540);

    $this->deleteJson("{$this->base}/checks/{$checkId}/items/{$lineId}")
        ->assertOk()
        ->assertJsonPath('data.total', 0)
        ->assertJsonCount(0, 'data.items');
});

it('sends lines to the kitchen once and then locks them', function () {
    $checkId = posOpenCheck($this->base, $this->outletId);
    $lineId = $this->postJson("{$this->base}/checks/{$checkId}/items", ['menu_item_id' => $this->beerId, 'quantity' => 1])
        ->json('data.items.0.id');

    $this->postJson("{$this->base}/checks/{$checkId}/kot")
        ->assertOk()
        ->assertJsonPath('data.items.0.sent_to_kitchen', true);

    expect(AuditLog::query()->where('event', 'fb.kot_sent')->count())->toBe(1);

    $this->postJson("{$this->base}/checks/{$checkId}/kot")
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Nothing new to send to the kitchen.');

    $this->patchJson("{$this->base}/checks/{$checkId}/items/{$lineId}", ['quantity' => 2])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This item has already gone to the kitchen.');
});

it('settles the check, sending any unsent lines first, and then closes it', function () {
    $checkId = posOpenCheck($this->base, $this->outletId);
    $this->postJson("{$this->base}/checks/{$checkId}/items", ['menu_item_id' => $this->beerId, 'quantity' => 2]);

    $this->postJson("{$this->base}/checks/{$checkId}/settle", ['payment_method' => 'Cash'])
        ->assertOk()
        ->assertJsonPath('data.status', 'Settled')
        ->assertJsonPath('data.payment_method', 'Cash')
        ->assertJsonPath('data.total', 700)
        ->assertJsonPath('data.items.0.sent_to_kitchen', true);

    expect(AuditLog::query()->where('event', 'fb.check_settled')->count())->toBe(1);

    $this->postJson("{$this->base}/checks/{$checkId}/items", ['menu_item_id' => $this->coffeeId, 'quantity' => 1])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This check is already settled.');
});

it('will not settle an empty check or an unknown payment method', function () {
    $checkId = posOpenCheck($this->base, $this->outletId);

    $this->postJson("{$this->base}/checks/{$checkId}/settle", ['payment_method' => 'Cash'])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Add at least one item before settling.');

    $this->postJson("{$this->base}/checks/{$checkId}/items", ['menu_item_id' => $this->beerId, 'quantity' => 1]);

    $this->postJson("{$this->base}/checks/{$checkId}/settle", ['payment_method' => 'Bitcoin'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('payment_method');
});

it('voids an empty open check and takes it off the open list and the night audit', function () {
    $checkId = posOpenCheck($this->base, $this->outletId);

    $this->postJson("{$this->base}/checks/{$checkId}/void")
        ->assertOk()
        ->assertJsonPath('data.status', 'Voided');

    expect(DB::table('fb_checks')->where('id', $checkId)->value('status'))->toBe('Voided');
    expect(DB::table('audit_logs')->where('event', 'fb.check_voided')->count())->toBe(1);

    $this->getJson("{$this->base}/checks?outlet_id={$this->outletId}")
        ->assertOk()
        ->assertJsonMissing(['id' => $checkId]);

    $desk = Access::userWith(['front_desk.view']);
    $desk->properties()->attach($this->hotel);
    Sanctum::actingAs($desk);

    $response = $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertOk();
    $openChecks = collect($response->json('data.checks'))->firstWhere('key', 'fb_checks');
    expect($openChecks)->toMatchArray(['severity' => 'passed', 'count' => 0]);
});

it('will not void a check that has items, and leaves it open', function () {
    $checkId = posOpenCheck($this->base, $this->outletId);
    $this->postJson("{$this->base}/checks/{$checkId}/items", ['menu_item_id' => $this->beerId, 'quantity' => 1])->assertOk();

    $this->postJson("{$this->base}/checks/{$checkId}/void")
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This check has items, so it must be settled, not voided.');

    expect(DB::table('fb_checks')->where('id', $checkId)->value('status'))->toBe('Open');
    expect(DB::table('audit_logs')->where('event', 'fb.check_voided')->count())->toBe(0);
});

it('will not void a check that is already settled', function () {
    $checkId = posOpenCheck($this->base, $this->outletId);
    $this->postJson("{$this->base}/checks/{$checkId}/items", ['menu_item_id' => $this->beerId, 'quantity' => 1])->assertOk();
    $this->postJson("{$this->base}/checks/{$checkId}/settle", ['payment_method' => 'Cash'])->assertOk();

    $this->postJson("{$this->base}/checks/{$checkId}/void")
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This check is already settled.');

    expect(DB::table('fb_checks')->where('id', $checkId)->value('status'))->toBe('Settled');
});

it('lists only the open checks at an outlet', function () {
    $openId = posOpenCheck($this->base, $this->outletId);
    $settledId = posOpenCheck($this->base, $this->outletId);
    $this->postJson("{$this->base}/checks/{$settledId}/items", ['menu_item_id' => $this->beerId, 'quantity' => 1]);
    $this->postJson("{$this->base}/checks/{$settledId}/settle", ['payment_method' => 'Card']);

    $ids = collect($this->getJson("{$this->base}/checks?outlet_id={$this->outletId}")->assertOk()->json('data'))->pluck('id');

    expect($ids->all())->toBe([$openId]);
});

it('will not show a check that belongs to another hotel', function () {
    $otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Davao Inn', 'short_code' => 'DVO']));
    $otherOutlet = posOutlet($otherHotel->id, 'Lobby Lounge');
    $otherCheck = DB::table('fb_checks')->insertGetId([
        'code' => 'CHK-999999',
        'property_id' => $otherHotel->id,
        'fb_outlet_id' => $otherOutlet,
        'service' => 'Dine In',
        'status' => 'Open',
        'business_date' => '2026-12-12',
        'total' => 0,
        'opened_by' => 'Someone else',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->getJson("{$this->base}/checks/{$otherCheck}")->assertNotFound();
});

function posRoom(int $propertyId, string $roomNumber): int
{
    // Room type codes are unique per hotel, so the helper reuses the hotel's standard type when it already exists.
    $typeId = DB::table('room_types')->where('property_id', $propertyId)->where('room_type_code', 'STD')->value('id')
        ?? RoomType::forceCreate(['property_id' => $propertyId, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500])->id;

    return DB::table('rooms')->insertGetId([
        'property_id' => $propertyId,
        'room_number' => $roomNumber,
        'room_type_id' => $typeId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('stores the room of a room-service check', function () {
    posRoom($this->hotel->id, '101');

    $this->postJson("{$this->base}/checks", ['outlet_id' => $this->outletId, 'service' => 'Room Service', 'room_number' => '101'])
        ->assertCreated()
        ->assertJsonPath('data.room_number', '101');

    $this->assertDatabaseHas('fb_checks', ['room_number' => '101', 'service' => 'Room Service']);
});

it('refuses a room that is not in this hotel', function () {
    $otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));
    posRoom($otherHotel->id, '999');

    $this->postJson("{$this->base}/checks", ['outlet_id' => $this->outletId, 'service' => 'Room Service', 'room_number' => '999'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('room_number');
});

it('lists the room numbers of this hotel only, in order', function () {
    $otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));
    posRoom($this->hotel->id, '102');
    posRoom($this->hotel->id, '101');
    posRoom($otherHotel->id, '999');

    $this->getJson("{$this->base}/rooms")
        ->assertOk()
        ->assertExactJson(['data' => ['101', '102']]);
});

function posInHouseFolio(int $propertyId, string $roomNumber): int
{
    $roomId = posRoom($propertyId, $roomNumber);
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Maria', 'full_name' => 'Maria Santos', 'created_at' => now(), 'updated_at' => now()]);

    $reservationId = DB::table('reservations')->insertGetId([
        'code' => 'RES-'.str()->random(8),
        'property_id' => $propertyId,
        'guest_id' => $guestId,
        'guest_name' => 'Maria Santos',
        'status' => 'Checked In',
        'source' => 'Manual',
        'booking_type' => 'Individual',
        'room_id' => $roomId,
        'room_type_id' => DB::table('rooms')->where('id', $roomId)->value('room_type_id'),
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-13',
        'nights' => 2,
        'adults' => 1,
        'amount_before_tax' => 0,
        'tax_amount' => 0,
        'amount_after_tax' => 0,
        'advance_paid' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    app(Folios::class)->openMissing(Property::findOrFail($propertyId));

    return (int) DB::table('folios')->where('reservation_id', $reservationId)->value('id');
}

it('charges a room-service check to the in-house guest\'s folio with VAT from the food and beverage code', function () {
    Finance::taxCodes($this->hotel->id);
    $folioId = posInHouseFolio($this->hotel->id, '101');

    $checkId = $this->postJson("{$this->base}/checks", ['outlet_id' => $this->outletId, 'service' => 'Room Service', 'room_number' => '101'])
        ->assertCreated()->json('data.id');
    $this->postJson("{$this->base}/checks/{$checkId}/items", ['menu_item_id' => $this->beerId, 'quantity' => 2])->assertOk();

    $this->postJson("{$this->base}/checks/{$checkId}/settle", ['payment_method' => 'Charge to room'])
        ->assertOk()
        ->assertJsonPath('data.status', 'Settled')
        ->assertJsonPath('data.payment_method', 'Charge to room');

    $this->assertDatabaseHas('fb_checks', ['id' => $checkId, 'folio_id' => $folioId, 'status' => 'Settled']);
    $this->assertDatabaseHas('folio_charges', [
        'folio_id' => $folioId,
        'charge_type' => 'Food & Beverage',
        'amount' => 700,
        'gst_amount' => 84,
        'total' => 784,
        'idempotency_key' => "fb-check:{$checkId}",
    ]);
    expect((float) DB::table('folios')->where('id', $folioId)->value('grand_total'))->toEqual(784.0);
});

it('refuses to charge a check to a room when food and beverage has no transaction code, and leaves the check open', function () {
    $folioId = posInHouseFolio($this->hotel->id, '101');

    $checkId = $this->postJson("{$this->base}/checks", ['outlet_id' => $this->outletId, 'service' => 'Room Service', 'room_number' => '101'])
        ->assertCreated()->json('data.id');
    $this->postJson("{$this->base}/checks/{$checkId}/items", ['menu_item_id' => $this->beerId, 'quantity' => 2])->assertOk();

    $this->postJson("{$this->base}/checks/{$checkId}/settle", ['payment_method' => 'Charge to room'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('charge_type');

    $this->assertDatabaseHas('fb_checks', ['id' => $checkId, 'status' => 'Open']);
    expect(DB::table('folio_charges')->where('folio_id', $folioId)->count())->toBe(0);
});

it('refuses a room charge when the stay has room charges turned off, and leaves the check open for another payment', function () {
    Finance::taxCodes($this->hotel->id);
    $folioId = posInHouseFolio($this->hotel->id, '101');
    DB::table('reservations')->where('id', DB::table('folios')->where('id', $folioId)->value('reservation_id'))->update(['room_charges_allowed' => false]);

    $checkId = $this->postJson("{$this->base}/checks", ['outlet_id' => $this->outletId, 'service' => 'Room Service', 'room_number' => '101'])
        ->assertCreated()->json('data.id');
    $this->postJson("{$this->base}/checks/{$checkId}/items", ['menu_item_id' => $this->beerId, 'quantity' => 1])->assertOk();

    $this->postJson("{$this->base}/checks/{$checkId}/settle", ['payment_method' => 'Charge to room'])
        ->assertUnprocessable()->assertJsonValidationErrors('charge_type');

    $this->assertDatabaseHas('fb_checks', ['id' => $checkId, 'status' => 'Open']);
    expect(DB::table('folio_charges')->count())->toBe(0);
});

it('refuses a room charge when no guest is checked in to the room', function () {
    posRoom($this->hotel->id, '102');

    $checkId = $this->postJson("{$this->base}/checks", ['outlet_id' => $this->outletId, 'service' => 'Room Service', 'room_number' => '102'])
        ->assertCreated()->json('data.id');
    $this->postJson("{$this->base}/checks/{$checkId}/items", ['menu_item_id' => $this->coffeeId, 'quantity' => 1])->assertOk();

    $this->postJson("{$this->base}/checks/{$checkId}/settle", ['payment_method' => 'Charge to room'])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'No guest is checked in to room 102 with an open folio.');

    $this->assertDatabaseHas('fb_checks', ['id' => $checkId, 'status' => 'Open']);
    expect(DB::table('folio_charges')->count())->toBe(0);
});

it('refuses a room charge on a check with no room chosen', function () {
    $checkId = $this->postJson("{$this->base}/checks", ['outlet_id' => $this->outletId, 'service' => 'Dine In', 'table_label' => '4'])
        ->assertCreated()->json('data.id');
    $this->postJson("{$this->base}/checks/{$checkId}/items", ['menu_item_id' => $this->beerId, 'quantity' => 1])->assertOk();

    $this->postJson("{$this->base}/checks/{$checkId}/settle", ['payment_method' => 'Charge to room'])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Choose the room this check is charged to.');

    $this->assertDatabaseHas('fb_checks', ['id' => $checkId, 'status' => 'Open']);
});
