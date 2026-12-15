<?php

use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);

    $this->desk = Access::userWith(['front_desk.view']);
    $this->desk->properties()->attach($this->hotel);

    $this->standard = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 1000, 'adults_capacity' => 4, 'children_capacity' => 1]);

    $this->roomId = DB::table('rooms')->insertGetId([
        'property_id' => $this->hotel->id,
        'room_number' => '101',
        'room_type_id' => $this->standard->id,
        'housekeeping_status' => 'Clean',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

/**
 * A two-night stay from 2026-12-11 to 2026-12-13 by default.
 *
 * @param  array<string, mixed>  $attributes
 */
function drStay(array $attributes = []): int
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
    ], $attributes));
}

function drUrl(string $report, string $query = ''): string
{
    return '/api/properties/'.test()->hotel->id.'/reports/'.$report.($query !== '' ? '?'.$query : '');
}

it('lists arrivals for the date, leaving out cancelled bookings and waitlist entries', function () {
    $arriving = drStay(['status' => 'Confirmed']);
    $arrived = drStay(['status' => 'Checked In', 'room_id' => test()->roomId]);
    drStay(['status' => 'Cancelled', 'check_in_date' => '2026-12-11']);
    drStay(['status' => 'Waitlist', 'check_in_date' => '2026-12-11']);
    drStay(['status' => 'Confirmed', 'check_in_date' => '2026-12-12']);
    Sanctum::actingAs($this->desk);

    $response = $this->getJson(drUrl('arrivals-departures'))->assertOk()
        ->assertJsonPath('data.date', '2026-12-11');

    $refs = collect($response->json('data.arrivals'))->pluck('ref');
    expect($refs)->toHaveCount(2)
        ->and($refs)->toContain(DB::table('reservations')->where('id', $arriving)->value('code'))
        ->and($refs)->toContain(DB::table('reservations')->where('id', $arrived)->value('code'));
});

it('lists departures for the date, once guests are in the hotel or gone', function () {
    drStay(['status' => 'Checked In', 'room_id' => test()->roomId, 'check_in_date' => '2026-12-09', 'check_out_date' => '2026-12-11']);
    drStay(['status' => 'Checked Out', 'check_in_date' => '2026-12-09', 'check_out_date' => '2026-12-11']);
    drStay(['status' => 'Confirmed', 'check_in_date' => '2026-12-09', 'check_out_date' => '2026-12-11']);
    Sanctum::actingAs($this->desk);

    $this->getJson(drUrl('arrivals-departures', 'date=2026-12-11'))->assertOk()
        ->assertJsonCount(2, 'data.departures')
        ->assertJsonCount(0, 'data.arrivals');
});

it('lists no-shows for the arrival date and cancellations for the day they were recorded', function () {
    drStay(['status' => 'No Show', 'check_in_date' => '2026-12-11']);
    drStay(['status' => 'Cancelled', 'check_in_date' => '2026-12-15', 'cancelled_on' => '2026-12-11 09:30:00', 'cancellation_reason' => 'Guest request']);
    drStay(['status' => 'Cancelled', 'check_in_date' => '2026-12-15', 'cancelled_on' => '2026-12-10 09:30:00', 'cancellation_reason' => 'Other']);
    Sanctum::actingAs($this->desk);

    $this->getJson(drUrl('no-shows-cancellations', 'date=2026-12-11'))->assertOk()
        ->assertJsonCount(1, 'data.no_shows')
        ->assertJsonCount(1, 'data.cancellations')
        ->assertJsonPath('data.cancellations.0.cancellation_reason', 'Guest request');
});

it('lists guests in the hotel on the night of the date, including an overstay on the business date', function () {
    drStay(['status' => 'Checked In', 'room_id' => test()->roomId, 'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12']);
    drStay(['status' => 'Checked In', 'room_id' => null, 'check_in_date' => '2026-12-08', 'check_out_date' => '2026-12-10']);
    drStay(['status' => 'Checked Out', 'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-11']);
    Sanctum::actingAs($this->desk);

    // The overstay (left on the 10th, still checked in) keeps the room on the business date.
    $this->getJson(drUrl('in-house'))->assertOk()
        ->assertJsonCount(2, 'data.guests');

    // A future night does not include the overstay, which is not due to be in the hotel then.
    $this->getJson(drUrl('in-house', 'date=2026-12-13'))->assertOk()
        ->assertJsonCount(0, 'data.guests');
});

it('defaults every report to the business date and refuses a malformed date', function () {
    Sanctum::actingAs($this->desk);

    $this->getJson(drUrl('arrivals-departures'))->assertOk()->assertJsonPath('data.date', '2026-12-11');
    $this->getJson(drUrl('no-shows-cancellations'))->assertOk()->assertJsonPath('data.date', '2026-12-11');
    $this->getJson(drUrl('in-house'))->assertOk()->assertJsonPath('data.date', '2026-12-11');

    $this->getJson(drUrl('in-house', 'date=11-12-2026'))->assertUnprocessable()->assertJsonValidationErrors(['date']);
});
