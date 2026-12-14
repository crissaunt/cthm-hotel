<?php

use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-12']);

    $this->attendant = Access::userWith(['housekeeping.view', 'housekeeping.update']);
    $this->attendant->properties()->attach($this->hotel);

    $this->supervisor = Access::userWith(['housekeeping.view', 'housekeeping.update', 'housekeeping.supervise']);
    $this->supervisor->properties()->attach($this->hotel);

    $type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    $this->roomId = DB::table('rooms')->insertGetId([
        'property_id' => $this->hotel->id,
        'room_number' => '101',
        'room_type_id' => $type->id,
        'floor' => '1',
        'housekeeping_status' => 'Clean',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    // Guest laundry needs a guest checked into the room, so the room has one for these tests.
    lnInHouse($this->hotel->id, $this->roomId, $type->id);

    $this->shirtRateId = lnRate($this->hotel->id, 'Shirt', 'Wash & Iron', 50, 80);
    lnRate($this->hotel->id, 'Shirt', 'Dry Clean', 120, null);
    $this->base = "/api/properties/{$this->hotel->id}/housekeeping";
});

function lnRate(int $propertyId, string $item, string $service, float $rate, ?float $express, bool $disabled = false): int
{
    return DB::table('laundry_rates')->insertGetId([
        'property_id' => $propertyId,
        'item_name' => $item,
        'service_type' => $service,
        'rate' => $rate,
        'express_rate' => $express,
        'disabled' => $disabled,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function lnInHouse(int $propertyId, int $roomId, int $roomTypeId): void
{
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Maria', 'full_name' => 'Maria Santos', 'created_at' => now(), 'updated_at' => now()]);

    DB::table('reservations')->insert([
        'code' => 'RES-'.str()->random(8),
        'property_id' => $propertyId,
        'guest_id' => $guestId,
        'guest_name' => 'Maria Santos',
        'status' => 'Checked In',
        'source' => 'Manual',
        'booking_type' => 'Individual',
        'room_id' => $roomId,
        'room_type_id' => $roomTypeId,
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
}

function lnPickup(array $overrides = []): array
{
    return array_merge([
        'order_type' => 'Guest',
        'room_id' => test()->roomId,
        'guest_name' => 'Maria Santos',
        'items' => [['item_name' => 'Shirt', 'service_type' => 'Wash & Iron', 'qty' => 2]],
    ], $overrides);
}

describe('access', function () {
    it('refuses the laundry board to a user without housekeeping.view', function () {
        $desk = Access::userWith(['front_desk.view']);
        $desk->properties()->attach($this->hotel);
        Sanctum::actingAs($desk);

        $this->getJson($this->base.'/laundry')->assertForbidden();
    });

    it('lets only a supervisor change the price menu', function () {
        Sanctum::actingAs($this->attendant);

        $this->postJson($this->base.'/laundry/rates', ['item_name' => 'Towel', 'service_type' => 'Wash & Iron', 'rate' => 30])
            ->assertForbidden();
        $this->patchJson($this->base.'/laundry/rates/'.$this->shirtRateId, ['rate' => 1])
            ->assertForbidden();
    });
});

describe('logging a request', function () {
    it('logs a pickup request priced from the menu', function () {
        Sanctum::actingAs($this->attendant);

        $response = $this->postJson($this->base.'/laundry', lnPickup())
            ->assertCreated()
            ->assertJsonPath('data.status', 'Requested')
            ->assertJsonPath('data.total', 100)
            ->assertJsonPath('data.items.0.amount', 100);

        expect($response->json('data.code'))->toStartWith('LND-');
        $this->assertDatabaseHas('laundry_orders', ['room_id' => $this->roomId, 'status' => 'Requested', 'collected_at' => null]);
    });

    it('takes the laundry away at once when collected now', function () {
        Sanctum::actingAs($this->attendant);

        $this->postJson($this->base.'/laundry', lnPickup(['collect_now' => true]))
            ->assertCreated()
            ->assertJsonPath('data.status', 'Collected');

        $this->assertDatabaseHas('laundry_orders', ['status' => 'Collected', 'collected_by_id' => $this->attendant->id]);
    });

    it('prices express at the express rate and a complimentary order at zero', function () {
        Sanctum::actingAs($this->attendant);

        $this->postJson($this->base.'/laundry', lnPickup(['express' => true]))
            ->assertJsonPath('data.total', 160);
        $this->postJson($this->base.'/laundry', lnPickup(['complimentary' => true]))
            ->assertJsonPath('data.total', 0);
    });

    it('refuses an item with no rate on the menu', function () {
        Sanctum::actingAs($this->attendant);

        $this->postJson($this->base.'/laundry', lnPickup(['items' => [['item_name' => 'Gown', 'service_type' => 'Wash & Iron', 'qty' => 1]]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);
    });

    it('needs a room for a guest order and a label for a house order', function () {
        Sanctum::actingAs($this->attendant);

        $this->postJson($this->base.'/laundry', lnPickup(['room_id' => null]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['room_id']);

        $this->postJson($this->base.'/laundry', ['order_type' => 'House', 'items' => [['item_name' => 'Shirt', 'service_type' => 'Wash & Iron', 'qty' => 1]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['house_label']);
    });
});

describe('moving an order on', function () {
    it('goes Requested, Collected, In Process, Ready one step at a time', function () {
        Sanctum::actingAs($this->attendant);
        $orderId = $this->postJson($this->base.'/laundry', lnPickup())->json('data.id');

        foreach (['Collected', 'In Process', 'Ready'] as $status) {
            $this->postJson($this->base."/laundry/{$orderId}/advance")->assertJsonPath('data.status', $status);
        }

        $this->postJson($this->base."/laundry/{$orderId}/advance")->assertUnprocessable();
    });

    it('returns and delivers from Ready, noting what came back short', function () {
        Sanctum::actingAs($this->attendant);
        $orderId = $this->postJson($this->base.'/laundry', lnPickup())->json('data.id');
        $itemId = DB::table('laundry_order_items')->where('laundry_order_id', $orderId)->value('id');
        $this->postJson($this->base."/laundry/{$orderId}/advance");
        $this->postJson($this->base."/laundry/{$orderId}/advance");
        $this->postJson($this->base."/laundry/{$orderId}/advance");

        $this->postJson($this->base."/laundry/{$orderId}/deliver", ['returned' => [['item_id' => $itemId, 'returned_qty' => 1]]])
            ->assertJsonPath('data.status', 'Delivered')
            ->assertJsonPath('data.shortage_note', 'Shirt: 1 of 2 back')
            ->assertJsonPath('data.items.0.returned_qty', 1);
    });

    it('delivers straight from In Process when the laundry is returned without a final check', function () {
        Sanctum::actingAs($this->attendant);
        $orderId = $this->postJson($this->base.'/laundry', lnPickup(['collect_now' => true]))->json('data.id');
        $this->postJson($this->base."/laundry/{$orderId}/advance");
        $itemId = DB::table('laundry_order_items')->where('laundry_order_id', $orderId)->value('id');

        $this->postJson($this->base."/laundry/{$orderId}/deliver", ['returned' => [['item_id' => $itemId, 'returned_qty' => 2]]])
            ->assertJsonPath('data.status', 'Delivered')
            ->assertJsonPath('data.shortage_note', null);
    });

    it('refuses to deliver an order that has not been collected', function () {
        Sanctum::actingAs($this->attendant);
        $orderId = $this->postJson($this->base.'/laundry', lnPickup())->json('data.id');
        $itemId = DB::table('laundry_order_items')->where('laundry_order_id', $orderId)->value('id');

        $this->postJson($this->base."/laundry/{$orderId}/deliver", ['returned' => [['item_id' => $itemId, 'returned_qty' => 2]]])
            ->assertUnprocessable();
    });

    it('refuses a return of more items than were sent', function () {
        Sanctum::actingAs($this->attendant);
        $orderId = $this->postJson($this->base.'/laundry', lnPickup(['collect_now' => true]))->json('data.id');
        $itemId = DB::table('laundry_order_items')->where('laundry_order_id', $orderId)->value('id');

        $this->postJson($this->base."/laundry/{$orderId}/deliver", ['returned' => [['item_id' => $itemId, 'returned_qty' => 5]]])
            ->assertUnprocessable();
    });

    it('keeps the ready-by time on the order', function () {
        Sanctum::actingAs($this->attendant);

        $this->postJson($this->base.'/laundry', lnPickup(['ready_by' => '2026-12-14 20:00']))
            ->assertCreated()
            ->assertJsonPath('data.ready_by', '2026-12-14 20:00');
    });

    it('cancels an open order but not a delivered one', function () {
        Sanctum::actingAs($this->attendant);
        $orderId = $this->postJson($this->base.'/laundry', lnPickup())->json('data.id');

        $this->postJson($this->base."/laundry/{$orderId}/cancel")->assertJsonPath('data.status', 'Cancelled');
        $this->postJson($this->base."/laundry/{$orderId}/cancel")->assertUnprocessable();
    });
});

describe('board', function () {
    it('groups orders into requests, in hand and recent', function () {
        Sanctum::actingAs($this->attendant);
        $this->postJson($this->base.'/laundry', lnPickup());
        $this->postJson($this->base.'/laundry', lnPickup(['collect_now' => true]));

        $this->getJson($this->base.'/laundry')
            ->assertOk()
            ->assertJsonCount(1, 'data.requests')
            ->assertJsonCount(1, 'data.in_hand')
            ->assertJsonCount(0, 'data.recent');
    });
});

it('refuses a guest laundry order for a room with no guest checked in and logs nothing', function () {
    $vacantRoomId = DB::table('rooms')->insertGetId([
        'property_id' => $this->hotel->id,
        'room_number' => '102',
        'room_type_id' => DB::table('rooms')->where('id', $this->roomId)->value('room_type_id'),
        'housekeeping_status' => 'Clean',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Sanctum::actingAs($this->attendant);

    $this->postJson($this->base.'/laundry', lnPickup(['room_id' => $vacantRoomId]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('room_id');

    expect(DB::table('laundry_orders')->count())->toBe(0);
});
