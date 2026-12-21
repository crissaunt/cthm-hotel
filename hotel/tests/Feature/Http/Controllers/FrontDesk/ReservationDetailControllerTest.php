<?php

use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    $this->otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));

    $this->desk = Access::userWith(['front_desk.view']);
    $this->desk->properties()->attach($this->hotel);

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
});

/**
 * Insert a checked-in stay of one night with a folio and a security deposit of 5,000.
 */
function detailStay(int $propertyId, int $typeId, bool $withDeposit = true): int
{
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Ananya', 'full_name' => 'Ananya Das', 'phone' => '+91 98100 11006', 'email' => 'ananya@example.com', 'created_at' => now(), 'updated_at' => now()]);

    $reservationId = DB::table('reservations')->insertGetId([
        'code' => 'RES-'.str()->random(8),
        'property_id' => $propertyId,
        'guest_id' => $guestId,
        'guest_name' => 'Ananya Das',
        'status' => 'Checked In',
        'source' => 'Manual',
        'booking_type' => 'Individual',
        'room_type_id' => $typeId,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-12',
        'nights' => 1,
        'adults' => 1,
        'amount_before_tax' => 2700,
        'tax_amount' => 135,
        'amount_after_tax' => 2835,
        'advance_paid' => 0,
        'special_requests' => 'High floor',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $folioId = DB::table('folios')->insertGetId([
        'code' => 'FOLIO-2026-00001',
        'property_id' => $propertyId,
        'reservation_id' => $reservationId,
        'guest_name' => 'Ananya Das',
        'status' => 'Open',
        'grand_total' => 2835,
        'payments_total' => $withDeposit ? 5000 : 0,
        'balance' => $withDeposit ? -2165 : 2835,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // The room night the audit posted, which the folio total already includes.
    DB::table('folio_charges')->insert(['folio_id' => $folioId, 'reservation_id' => $reservationId, 'posting_date' => '2026-12-11', 'stay_date' => '2026-12-11', 'charge_type' => 'Room', 'entry_kind' => 'Charge', 'amount' => 2700, 'gst_amount' => 135, 'total' => 2835, 'created_at' => now(), 'updated_at' => now()]);

    if ($withDeposit) {
        DB::table('folio_payments')->insert([
            'folio_id' => $folioId,
            'posting_date' => '2026-12-11',
            'payment_kind' => 'Security Deposit',
            'mode' => 'Cash',
            'amount' => 5000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    return $reservationId;
}

it('shows a reservation with its guest, room and folio, and a deposit recorded as a payment before the deposit ledger as not yet reconciled', function () {
    $reservationId = detailStay($this->hotel->id, $this->type->id);
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}")
        ->assertOk()
        ->assertJsonPath('data.ref', fn (string $ref) => str_starts_with($ref, 'RES-'))
        ->assertJsonPath('data.guest.name', 'Ananya Das')
        ->assertJsonPath('data.guest.phone', '+91 98100 11006')
        ->assertJsonPath('data.room.type', 'Standard')
        ->assertJsonPath('data.stay.rate_per_night', 2700)
        ->assertJsonPath('data.folio.balance', -2165)
        ->assertJsonPath('data.security_deposit.held', 0)
        ->assertJsonPath('data.security_deposit.legacy_unreconciled', 5000)
        ->assertJsonPath('data.special_requests', 'High floor');
});

it('does not show a reservation of another hotel', function () {
    $otherType = RoomType::forceCreate(['property_id' => $this->otherHotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    $reservationId = detailStay($this->otherHotel->id, $otherType->id);
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}")->assertNotFound();
});

it('saves and clears the special requests of a stay', function () {
    $reservationId = detailStay($this->hotel->id, $this->type->id);
    Sanctum::actingAs($this->desk);

    $this->patchJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}/special-requests", [
        'special_requests' => '  Late check-in, extra pillows  ',
    ])->assertOk();

    expect(DB::table('reservations')->where('id', $reservationId)->value('special_requests'))->toBe('Late check-in, extra pillows');

    $this->patchJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}/special-requests", [
        'special_requests' => '',
    ])->assertOk();

    expect(DB::table('reservations')->where('id', $reservationId)->value('special_requests'))->toBeNull();
});

it('adds an instruction to a stay and marks it done', function () {
    $reservationId = detailStay($this->hotel->id, $this->type->id);
    Sanctum::actingAs($this->desk);

    $instructionId = $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}/instructions", [
        'department' => 'Housekeeping',
        'instruction' => 'Fruit basket before arrival',
    ])->assertCreated()->json('data.id');

    $this->getJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}")
        ->assertJsonPath('data.instructions.0.department', 'Housekeeping')
        ->assertJsonPath('data.instructions.0.done', false);

    $this->patchJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}/instructions/{$instructionId}", ['done' => true])
        ->assertOk();

    $this->getJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}")
        ->assertJsonPath('data.instructions.0.done', true);
});

it('checks a guest out once the folio is settled', function () {
    $reservationId = detailStay($this->hotel->id, $this->type->id);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}/check-out")
        ->assertOk()
        ->assertJsonPath('data.status', 'Checked Out');

    expect(DB::table('reservations')->where('id', $reservationId)->value('status'))->toBe('Checked Out');
    // The deposit is more than the bill, so the folio stays open until the guest is refunded.
    expect(DB::table('folios')->where('reservation_id', $reservationId)->value('status'))->toBe('Open');
});

it('closes a settled folio at check-out', function () {
    $reservationId = detailStay($this->hotel->id, $this->type->id);
    DB::table('folios')->where('reservation_id', $reservationId)->update(['payments_total' => 2835, 'balance' => 0]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}/check-out")->assertOk();

    $folio = DB::table('folios')->where('reservation_id', $reservationId)->first();
    expect($folio->status)->toBe('Closed');
    expect($folio->closed_on)->not->toBeNull();
});

it('refuses check-out while the folio has an amount due', function () {
    $reservationId = detailStay($this->hotel->id, $this->type->id, withDeposit: false);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}/check-out")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('balance');

    expect(DB::table('reservations')->where('id', $reservationId)->value('status'))->toBe('Checked In');
});
