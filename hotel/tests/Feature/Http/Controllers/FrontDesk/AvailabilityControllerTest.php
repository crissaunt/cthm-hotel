<?php

use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-10']);

    $this->desk = Access::userWith(['front_desk.view']);
    $this->desk->properties()->attach($this->hotel);

    $this->standard = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 1000, 'adults_capacity' => 4, 'children_capacity' => 1]);
    $this->deluxe = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'DLX', 'room_type_name' => 'Deluxe', 'base_price' => 2000, 'adults_capacity' => 4, 'children_capacity' => 1]);

    foreach ([['101', $this->standard->id], ['102', $this->standard->id], ['201', $this->deluxe->id]] as [$number, $typeId]) {
        DB::table('rooms')->insert([
            'property_id' => $this->hotel->id,
            'room_number' => $number,
            'room_type_id' => $typeId,
            'housekeeping_status' => 'Clean',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
});

/**
 * @param  array<string, mixed>  $attributes
 */
function avStay(array $attributes = []): int
{
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.strtoupper(str()->random(8)), 'first_name' => 'Guest', 'full_name' => 'Guest', 'created_at' => now(), 'updated_at' => now()]);

    return DB::table('reservations')->insertGetId(array_merge([
        'code' => 'RES-'.strtoupper(str()->random(8)),
        'property_id' => test()->hotel->id,
        'guest_id' => $guestId,
        'guest_name' => 'Guest',
        'status' => 'Confirmed',
        'source' => 'Manual',
        'booking_type' => 'Individual',
        'room_type_id' => test()->standard->id,
        'check_in_date' => '2026-12-10',
        'check_out_date' => '2026-12-13',
        'nights' => 3,
        'adults' => 1,
        'amount_before_tax' => 0,
        'tax_amount' => 0,
        'amount_after_tax' => 0,
        'advance_paid' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

function avUrl(array $query): string
{
    return '/api/properties/'.test()->hotel->id.'/availability?'.http_build_query($query);
}

it('lists every room type with its free rooms and price, and offers no alternatives when the request is free', function () {
    Sanctum::actingAs($this->desk);

    $response = $this->getJson(avUrl(['check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12', 'adults' => 2, 'room_type_id' => $this->standard->id]))
        ->assertOk();

    expect($response->json('data.room_types'))->toHaveCount(2);
    expect($response->json('data.requested'))->toMatchArray(['id' => $this->standard->id, 'free_rooms' => 2, 'available' => true]);
    expect($response->json('data.alternatives'))->toBeNull();
    expect($response->json('data.can_waitlist'))->toBeFalse();
});

it('offers another room type and nearby dates, and allows a waitlist, when the requested type is full', function () {
    avStay(['check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-13']);
    avStay(['check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-13']);
    Sanctum::actingAs($this->desk);

    $response = $this->getJson(avUrl(['check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12', 'adults' => 2, 'room_type_id' => $this->standard->id]))
        ->assertOk();

    expect($response->json('data.requested'))->toMatchArray(['free_rooms' => 0, 'available' => false]);
    expect($response->json('data.can_waitlist'))->toBeTrue();
    expect(collect($response->json('data.alternatives.room_types'))->pluck('id')->all())->toBe([$this->deluxe->id]);

    // Only the 13th onwards is free for two nights of the standard type. Nothing before the business date is offered.
    $dates = collect($response->json('data.alternatives.dates'));
    expect($dates->pluck('check_in_date')->all())->toContain('2026-12-13');
    expect($dates->every(fn (array $date): bool => $date['check_in_date'] >= '2026-12-10'))->toBeTrue();
    expect($dates->every(fn (array $date): bool => $date['nights'] === 2))->toBeTrue();
});

it('treats a party too large for the room type as unavailable even with rooms free', function () {
    Sanctum::actingAs($this->desk);

    $response = $this->getJson(avUrl(['check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12', 'adults' => 5, 'room_type_id' => $this->standard->id]))
        ->assertOk();

    expect($response->json('data.requested'))->toMatchArray(['free_rooms' => 2, 'fits' => false, 'available' => false]);
    expect($response->json('data.can_waitlist'))->toBeTrue();
});

it('does not count waitlist rows as taken rooms', function () {
    avStay(['status' => 'Waitlist', 'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-13']);
    avStay(['status' => 'Waitlist', 'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-13']);
    Sanctum::actingAs($this->desk);

    $this->getJson(avUrl(['check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12', 'adults' => 2, 'room_type_id' => $this->standard->id]))
        ->assertOk()
        ->assertJsonPath('data.requested.free_rooms', 2)
        ->assertJsonPath('data.can_waitlist', false);
});

it('refuses a missing date, a check-out before check-in, and a room type of another hotel', function () {
    $other = Property::create(Access::propertyPayload(['property_name' => 'Other Hotel', 'short_code' => 'OTH']));
    $foreignType = RoomType::forceCreate(['property_id' => $other->id, 'room_type_code' => 'STD', 'room_type_name' => 'Foreign', 'base_price' => 900]);
    Sanctum::actingAs($this->desk);

    $this->getJson(avUrl(['adults' => 2]))->assertUnprocessable()->assertJsonValidationErrors(['check_in_date', 'check_out_date']);
    $this->getJson(avUrl(['check_in_date' => '2026-12-12', 'check_out_date' => '2026-12-10', 'adults' => 2]))->assertUnprocessable()->assertJsonValidationErrors('check_out_date');
    $this->getJson(avUrl(['check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12', 'adults' => 2, 'room_type_id' => $foreignType->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('room_type_id');
});

it('lets only attached users with front_desk.view read availability', function () {
    Sanctum::actingAs(Access::userWith(['night_audit.close']));
    $this->getJson(avUrl(['check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12', 'adults' => 2]))->assertForbidden();

    Sanctum::actingAs(Access::userWith(['front_desk.view']));
    $this->getJson(avUrl(['check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12', 'adults' => 2]))->assertForbidden();
});
