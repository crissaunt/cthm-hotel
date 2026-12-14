<?php

use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());

    $this->desk = Access::userWith(['front_desk.view']);
    $this->desk->properties()->attach($this->hotel);
});

it('describes each room type with the facts the desk needs to answer a guest', function () {
    RoomType::forceCreate([
        'property_id' => $this->hotel->id,
        'room_type_code' => 'DLX',
        'room_type_name' => 'Deluxe',
        'description' => 'Corner room with a balcony.',
        'base_price' => 2500,
        'base_occupancy' => 2,
        'adults_capacity' => 3,
        'children_capacity' => 1,
        'bed_type' => 'King',
        'room_view' => 'City',
        'air_conditioning' => 'AC',
        'bathroom' => 'Attached',
        'smoking_allowed' => false,
        'amenities' => 'Wi-Fi, Minibar',
    ]);
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/room-types")
        ->assertOk()
        ->assertJsonPath('data.0.description', 'Corner room with a balcony.')
        ->assertJsonPath('data.0.bed_type', 'King')
        ->assertJsonPath('data.0.room_view', 'City')
        ->assertJsonPath('data.0.air_conditioning', 'AC')
        ->assertJsonPath('data.0.bathroom', 'Attached')
        ->assertJsonPath('data.0.smoking_allowed', false)
        ->assertJsonPath('data.0.amenities', 'Wi-Fi, Minibar')
        ->assertJsonPath('data.0.base_occupancy', 2)
        ->assertJsonPath('data.0.adults_capacity', 3);
});

it('lists only the enabled nightly rate plans of this hotel, default first', function () {
    $other = Property::create(Access::propertyPayload(['property_name' => 'Other Hotel', 'short_code' => 'OTH']));

    $plan = fn (array $attributes): int => DB::table('rate_plans')->insertGetId(array_merge([
        'property_id' => $this->hotel->id,
        'rate_plan_name' => 'Plan',
        'code' => 'P'.strtoupper(str()->random(4)),
        'modifier_type' => 'Percent',
        'modifier_value' => 0,
        'is_default' => false,
        'disabled' => false,
        'billing_basis' => 'Nightly',
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));

    $plan(['rate_plan_name' => 'Corporate', 'code' => 'CORP', 'modifier_value' => -10]);
    $defaultId = $plan(['rate_plan_name' => 'Best available', 'code' => 'BAR', 'is_default' => true]);
    $plan(['rate_plan_name' => 'Retired', 'disabled' => true]);
    $plan(['rate_plan_name' => 'Hourly', 'billing_basis' => 'Hourly']);
    DB::table('rate_plans')->insert(['property_id' => $other->id, 'rate_plan_name' => 'Foreign', 'modifier_type' => 'Percent', 'modifier_value' => 0, 'billing_basis' => 'Nightly', 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);

    $plans = $this->getJson("/api/properties/{$this->hotel->id}/booking-options")
        ->assertOk()
        ->json('data.rate_plans');

    expect(collect($plans)->pluck('name')->all())->toBe(['Best available', 'Corporate']);
    expect($plans[0])->toMatchArray(['id' => $defaultId, 'is_default' => true, 'modifier_type' => 'Percent']);
    expect($plans[1])->toMatchArray(['code' => 'CORP', 'modifier_value' => -10.0]);
});

it('lists the payment arrangements and payment modes a booking can use', function () {
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/booking-options")
        ->assertOk()
        ->assertJsonPath('data.payment_arrangements', ['Deposit paid', 'Pay at hotel', 'Bill to company'])
        ->assertJsonPath('data.payment_modes.0', 'Cash')
        ->assertJsonFragment(['GCash'])
        ->assertJsonFragment(['Bank Transfer']);
});
