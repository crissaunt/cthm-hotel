<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Models\User;
use App\Models\VipLevel;
use App\Support\SampleData;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

/** Bookings that hold a room but are not confirmed yet: Requested, Held and Pending Payment. */
beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);
    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    $this->base = "/api/properties/{$this->hotel->id}";
    $this->desk = ubUser(['front_desk.view', 'reservations.amend']);
    Sanctum::actingAs($this->desk);
});

/** @param  list<string>  $permissions */
function ubUser(array $permissions): User
{
    $user = Access::userWith($permissions);
    $user->properties()->attach(test()->hotel);

    return $user;
}

/** @param  array<string, mixed>  $attributes */
function ubBooking(string $status, array $attributes = []): int
{
    $guest = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Leo', 'full_name' => 'Leo Cruz', 'created_at' => now(), 'updated_at' => now()]);

    return DB::table('reservations')->insertGetId(array_merge([
        'code' => 'RES-'.str()->random(8), 'property_id' => test()->hotel->id, 'guest_id' => $guest, 'guest_name' => 'Leo Cruz', 'status' => $status,
        'room_type_id' => test()->type->id, 'check_in_date' => '2026-12-11', 'check_out_date' => '2026-12-13', 'nights' => 2, 'adults' => 1,
        'amount_before_tax' => 5000, 'tax_amount' => 600, 'amount_after_tax' => 5600, 'advance_paid' => 0, 'created_at' => now(), 'updated_at' => now(),
    ], $attributes));
}

it('lists every booking still to arrive, confirmed or not', function () {
    foreach (['Confirmed', 'Pending Payment', 'Held', 'Requested', 'Waitlist', 'Quoted', 'Checked In', 'Checked Out', 'Cancelled', 'No Show'] as $status) {
        ubBooking($status);
    }

    $statuses = collect($this->getJson("{$this->base}/reservations?arriving=1")->assertOk()->json('data'))->pluck('status')->sort()->values()->all();

    expect($statuses)->toBe(['Confirmed', 'Held', 'Pending Payment', 'Requested']);
});

it('confirms a booking, ends its hold and records who did it', function (string $status) {
    $id = ubBooking($status, ['hold_expires_on' => '2026-12-11 18:00:00']);

    $this->postJson("{$this->base}/reservations/{$id}/confirm")->assertOk()->assertJsonPath('data.status', 'Confirmed');

    $this->assertDatabaseHas('reservations', ['id' => $id, 'status' => 'Confirmed', 'hold_expires_on' => null]);
    $this->getJson("{$this->base}/reservations/{$id}/history")
        ->assertJsonPath('data.0.action', 'confirmed')
        ->assertJsonPath('data.0.before.status', $status)
        ->assertJsonPath('data.0.after.status', 'Confirmed')
        ->assertJsonPath('data.0.by', $this->desk->name);
    $this->assertDatabaseHas('audit_logs', ['event' => 'reservation.confirmed', 'user_id' => $this->desk->id]);
})->with(['Requested', 'Held', 'Pending Payment']);

it('refuses to confirm a booking in any other status', function (string $status) {
    $id = ubBooking($status);

    $this->postJson("{$this->base}/reservations/{$id}/confirm")->assertUnprocessable()->assertJsonValidationErrors('status');

    $this->assertDatabaseHas('reservations', ['id' => $id, 'status' => $status]);
    $this->assertDatabaseCount('reservation_changes', 0);
})->with(['Confirmed', 'Waitlist', 'Quoted', 'Checked In', 'Cancelled', 'No Show']);

it('refuses to confirm a stay whose dates have passed', function () {
    $id = ubBooking('Held', ['check_in_date' => '2026-12-09', 'check_out_date' => '2026-12-11']);

    $this->postJson("{$this->base}/reservations/{$id}/confirm")->assertUnprocessable()->assertJsonValidationErrors('check_out_date');

    $this->assertDatabaseHas('reservations', ['id' => $id, 'status' => 'Held']);
});

it('refuses to confirm without the permission to change bookings', function () {
    $id = ubBooking('Held');
    Sanctum::actingAs(ubUser(['front_desk.view']));

    $this->postJson("{$this->base}/reservations/{$id}/confirm")->assertForbidden();
});

it('does not find a booking of another hotel', function () {
    $other = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));
    $id = ubBooking('Held', ['property_id' => $other->id]);

    $this->postJson("{$this->base}/reservations/{$id}/confirm")->assertNotFound();
});

it('warns at End of Day about arrivals that are due and not confirmed', function () {
    ubBooking('Held', ['code' => 'RES-DUE']);
    ubBooking('Pending Payment', ['check_in_date' => '2026-12-12', 'check_out_date' => '2026-12-14']);

    $check = collect($this->getJson("{$this->base}/night-audit/checks")->assertOk()->json('data.checks'))->firstWhere('key', 'unconfirmed_arrivals');

    expect($check)->toMatchArray(['severity' => 'warning', 'count' => 1])
        ->and($check['items'][0]['ref'])->toBe('RES-DUE');
});

it('never checks two sample guests into one room', function () {
    // The sample is random with a fixed seed. With a VIP level it reaches a guest due out and a guest due in on the same day.
    VipLevel::forceCreate(['property_id' => $this->hotel->id, 'code' => 'GOLD', 'name' => 'Gold', 'disabled' => false]);
    app(SampleData::class)->seed($this->hotel);

    $stays = DB::table('reservations')->where('property_id', $this->hotel->id)->where('status', 'Checked In')->pluck('room_id');

    expect($stays)->not->toBeEmpty()
        ->and($stays->duplicates()->all())->toBe([]);

    $occupancy = collect($this->getJson("{$this->base}/night-audit/checks")->assertOk()->json('data.checks'))->firstWhere('key', 'occupancy');
    expect($occupancy)->toMatchArray(['severity' => 'passed', 'count' => 0]);
});
