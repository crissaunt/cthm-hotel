<?php

use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);

    $this->desk = Access::userWith(['front_desk.view', 'night_audit.close']);
    $this->desk->properties()->attach($this->hotel);

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    $this->roomId = DB::table('rooms')->insertGetId([
        'property_id' => $this->hotel->id,
        'room_number' => '101',
        'room_type_id' => $this->type->id,
        'housekeeping_status' => 'Clean',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

/**
 * Insert a stay: three nights from 2026-12-10, 7,500 before tax and 900 tax.
 *
 * @param  array<string, mixed>  $attributes
 */
function auditStay(array $attributes = []): int
{
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Maria', 'full_name' => 'Maria Santos', 'id_number' => 'P1234567', 'created_at' => now(), 'updated_at' => now()]);

    // Check-in marks the room occupied, so a checked-in fixture does the same.
    if (($attributes['status'] ?? 'Checked In') === 'Checked In') {
        DB::table('rooms')->where('id', $attributes['room_id'] ?? test()->roomId)->update(['occupancy_status' => 'Occupied']);
    }

    return DB::table('reservations')->insertGetId(array_merge([
        'code' => 'RES-'.str()->random(8),
        'property_id' => test()->hotel->id,
        'guest_id' => $guestId,
        'guest_name' => 'Maria Santos',
        'status' => 'Checked In',
        'source' => 'Manual',
        'booking_type' => 'Individual',
        'room_type_id' => test()->type->id,
        'room_id' => test()->roomId,
        'check_in_date' => '2026-12-10',
        'check_out_date' => '2026-12-13',
        'nights' => 3,
        'adults' => 1,
        'amount_before_tax' => 7500,
        'tax_amount' => 900,
        'amount_after_tax' => 8400,
        'advance_paid' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

it('posts one room night per guest in house and rolls the business date forward', function () {
    auditStay();
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])
        ->assertOk()
        ->assertJsonPath('data.closed_date', '2026-12-11')
        ->assertJsonPath('data.next_business_date', '2026-12-12')
        ->assertJsonPath('data.room_nights', 1)
        ->assertJsonPath('data.room_nights_total', 2800)
        ->assertJsonPath('data.journal.0.code', 'Room')
        ->assertJsonPath('data.journal.0.debit', 2800);

    expect(DB::table('folio_charges')->where('charge_type', 'Room')->first())
        ->posting_date->toStartWith('2026-12-11')
        ->amount->toEqual(2500)
        ->gst_amount->toEqual(300)
        ->total->toEqual(2800);

    expect(DB::table('properties')->where('id', $this->hotel->id)->value('business_date'))->toStartWith('2026-12-12');
    $this->assertDatabaseHas('audit_logs', ['event' => 'night_audit.closed', 'property_id' => $this->hotel->id]);
});

it('refuses to close while a guest due to leave is still checked in', function () {
    auditStay(['check_out_date' => '2026-12-11']);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('departures');

    expect(DB::table('properties')->where('id', $this->hotel->id)->value('business_date'))->toStartWith('2026-12-11');
});

it('refuses the night audit without night_audit.close', function () {
    Sanctum::actingAs(Access::userWith(['front_desk.view', 'business_date.advance']));

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])->assertForbidden();
});

it('checks a confirmed guest in only when the room is assigned and the arrival is due', function () {
    $arrivalId = auditStay(['status' => 'Confirmed', 'check_in_date' => '2026-12-11', 'room_id' => null]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$arrivalId}/check-in")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('room_id');

    DB::table('reservations')->where('id', $arrivalId)->update(['room_id' => $this->roomId]);
    $futureId = auditStay(['status' => 'Confirmed', 'check_in_date' => '2026-12-20', 'room_id' => $this->roomId]);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$futureId}/check-in")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('check_in_date');

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$arrivalId}/check-in")
        ->assertOk()
        ->assertJsonPath('data.status', 'Checked In');

    expect(DB::table('reservations')->where('id', $arrivalId)->value('status'))->toBe('Checked In');
    expect(DB::table('rooms')->where('id', $this->roomId)->value('occupancy_status'))->toBe('Occupied');
});

it('refuses check-in while a past guest is still checked into the room', function () {
    auditStay(['guest_name' => 'Late Leaver', 'check_in_date' => '2026-12-08', 'check_out_date' => '2026-12-10']);
    $arrivalId = auditStay(['status' => 'Confirmed', 'check_in_date' => '2026-12-11']);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$arrivalId}/check-in")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['room_id' => 'still has a guest checked in']);
});

it('refuses check-in while the assigned room is dirty or out of order', function () {
    $arrivalId = auditStay(['status' => 'Confirmed', 'check_in_date' => '2026-12-11']);
    Sanctum::actingAs($this->desk);

    foreach (['Dirty', 'Out of Order'] as $status) {
        DB::table('rooms')->where('id', $this->roomId)->update(['housekeeping_status' => $status]);

        $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$arrivalId}/check-in")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('room_id');
    }

    DB::table('rooms')->where('id', $this->roomId)->update(['housekeeping_status' => 'Inspected']);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$arrivalId}/check-in")
        ->assertOk()
        ->assertJsonPath('data.status', 'Checked In');
});

it('lists the postings by the hotel clock', function () {
    DB::table('properties')->where('id', $this->hotel->id)->update(['timezone' => 'Asia/Manila']);
    auditStay();
    Sanctum::actingAs($this->desk);
    $this->travelTo('2026-12-11 18:05:00');

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])
        ->assertOk()
        ->assertJsonPath('data.journal.0.time', '02:05');
});
