<?php

use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

/** The search at the top of the front desk, and what staff read about a stay after it changed. */
beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);
    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    $this->guest = DB::table('guests')->insertGetId(['code' => 'G-1', 'first_name' => 'Ivan', 'full_name' => 'Ivan Aquino', 'created_at' => now(), 'updated_at' => now()]);
    $this->base = "/api/properties/{$this->hotel->id}";

    $user = Access::userWith(['front_desk.view']);
    $user->properties()->attach($this->hotel);
    Sanctum::actingAs($user);
});

function fsStay(string $code, string $status, string $arrival, string $departure, array $with = []): int
{
    return DB::table('reservations')->insertGetId($with + [
        'code' => $code, 'property_id' => test()->hotel->id, 'guest_id' => test()->guest, 'guest_name' => 'Ivan Aquino', 'status' => $status,
        'room_type_id' => test()->type->id, 'check_in_date' => $arrival, 'check_out_date' => $departure, 'nights' => 1, 'adults' => 1,
        'amount_before_tax' => 2500, 'tax_amount' => 0, 'amount_after_tax' => 2500, 'advance_paid' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('lists a guest in the hotel first, then arrivals by date, then past stays', function () {
    fsStay('RES-OLD', 'Checked Out', '2026-11-01', '2026-11-02');
    fsStay('RES-LATER', 'Confirmed', '2027-01-20', '2027-01-21');
    fsStay('RES-SOON', 'Confirmed', '2027-01-05', '2027-01-06');
    fsStay('RES-NOW', 'Checked In', '2026-12-10', '2026-12-12');

    $refs = fn (string $query): array => array_column($this->getJson("{$this->base}/reservations?{$query}")->assertOk()->json('data'), 'ref');

    expect($refs('search=aquino&limit=6'))->toBe(['RES-NOW', 'RES-SOON', 'RES-LATER', 'RES-OLD'])
        ->and($refs('search=aquino&limit=2'))->toBe(['RES-NOW', 'RES-SOON']);
    $this->getJson("{$this->base}/reservations?search=aquino&limit=500")->assertJsonValidationErrors('limit');
});

it('shows the day a guest really left, not the day they had booked', function () {
    fsStay('RES-1', 'Checked Out', '2026-12-09', '2026-12-13', ['check_out_business_date' => '2026-12-11']);

    $this->getJson("{$this->base}/guests")->assertOk()->assertJsonPath('data.0.reservations.0.left_on', '2026-12-11');
});

it('names the room types in the change history', function () {
    $suite = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STE', 'room_type_name' => 'Suite', 'base_price' => 4000]);
    $id = fsStay('RES-1', 'Confirmed', '2026-12-20', '2026-12-21');
    DB::table('reservation_changes')->insert([
        'property_id' => $this->hotel->id, 'reservation_id' => $id, 'action' => 'amended',
        'before' => json_encode(['room_type_id' => $this->type->id]), 'after' => json_encode(['room_type_id' => $suite->id]),
        'created_at' => now(),
    ]);

    $this->getJson("{$this->base}/reservations/{$id}/history")->assertOk()
        ->assertJsonPath('data.0.before.room_type', 'Standard')
        ->assertJsonPath('data.0.after.room_type', 'Suite');
});
