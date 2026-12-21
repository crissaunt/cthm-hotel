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
    DB::table('room_types')->where('id', $this->type->id)->update(['tax_percent' => 0]);
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '101', 'room_type_id' => $this->type->id, 'housekeeping_status' => 'Clean', 'created_at' => now(), 'updated_at' => now()]);
});

/**
 * A complete booking payload for the test hotel. Tests override the fields they check.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function bfBookingPayload(array $overrides = []): array
{
    return array_merge(bfBookingFields(), [
        'guest_name' => 'Maria Santos',
        'room_type_id' => test()->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-12',
        'adults' => 1,
    ], $overrides);
}

/**
 * Inserts a reservation row directly, for tests that start from an existing stay.
 *
 * @param  array<string, mixed>  $attributes
 */
function bfStay(array $attributes = []): int
{
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Guest', 'created_at' => now(), 'updated_at' => now()]);

    return DB::table('reservations')->insertGetId(array_merge([
        'code' => 'RES-'.str()->random(8),
        'property_id' => test()->hotel->id,
        'guest_id' => $guestId,
        'guest_name' => 'Ananya Das',
        'status' => 'Confirmed',
        'source' => 'Manual',
        'booking_type' => 'Individual',
        'room_type_id' => test()->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-12',
        'adults' => 1,
        'amount_before_tax' => 2500,
        'tax_amount' => 0,
        'amount_after_tax' => 2500,
        'advance_paid' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

it('refuses a booking with neither a phone nor an email', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", bfBookingPayload(['email' => null, 'phone' => null]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['phone', 'email']);

    $this->assertDatabaseCount('reservations', 0);
});

it('refuses a phone number that is not a phone number', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", bfBookingPayload(['phone' => '12', 'email' => null]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('phone');
});

it('refuses a deposit that is more than the booking total', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", bfBookingPayload([
        'payment_arrangement' => 'Deposit paid', 'payment_mode' => 'Cash', 'advance_amount' => 3000,
    ]))->assertUnprocessable()->assertJsonValidationErrors('advance_amount');

    $this->assertDatabaseCount('reservations', 0);
    $this->assertDatabaseCount('folio_payments', 0);
});

it('refuses a deposit without an amount or without a payment mode', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", bfBookingPayload([
        'payment_arrangement' => 'Deposit paid', 'payment_mode' => 'Cash', 'advance_amount' => 0,
    ]))->assertUnprocessable()->assertJsonValidationErrors('advance_amount');

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", bfBookingPayload([
        'payment_arrangement' => 'Deposit paid', 'advance_amount' => 500,
    ]))->assertUnprocessable()->assertJsonValidationErrors('payment_mode');

    $this->assertDatabaseCount('reservations', 0);
});

it('refuses an amount with a payment arrangement that is not a deposit', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", bfBookingPayload([
        'payment_arrangement' => 'Pay at hotel', 'payment_mode' => 'Cash', 'advance_amount' => 500,
    ]))->assertUnprocessable()->assertJsonValidationErrors('advance_amount');
});

it('posts one advance payment for a deposit and returns the same booking when the request is repeated', function () {
    Sanctum::actingAs($this->desk);

    $payload = bfBookingPayload([
        'payment_arrangement' => 'Deposit paid', 'payment_mode' => 'Cash', 'advance_amount' => 600,
        'payment_reference' => 'OR-1001', 'idempotency_key' => 'bf-key-1',
    ]);

    $first = $this->postJson("/api/properties/{$this->hotel->id}/reservations", $payload)->assertCreated();
    $reservationId = $first->json('data.id');

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", $payload)
        ->assertOk()
        ->assertJsonPath('data.id', $reservationId);

    $this->assertDatabaseCount('reservations', 1);

    $payments = DB::table('folio_payments')
        ->join('folios', 'folios.id', '=', 'folio_payments.folio_id')
        ->where('folios.reservation_id', $reservationId)
        ->get(['folio_payments.payment_kind', 'folio_payments.amount', 'folio_payments.mode', 'folio_payments.reference', 'folio_payments.posting_date']);

    expect($payments)->toHaveCount(1)
        ->and($payments->first())
        ->payment_kind->toBe('Advance')
        ->mode->toBe('Cash')
        ->reference->toBe('OR-1001')
        ->posting_date->toBe('2026-12-11');
    expect((float) $payments->first()->amount)->toBe(600.0);

    expect((float) DB::table('reservations')->where('id', $reservationId)->value('advance_paid'))->toBe(600.0);
    $this->assertDatabaseHas('audit_logs', ['event' => 'reservation.created', 'property_id' => $this->hotel->id]);
});

it('keeps the guest contact as entered and saves the special requests without repeated lines', function () {
    Sanctum::actingAs($this->desk);

    $response = $this->postJson("/api/properties/{$this->hotel->id}/reservations", bfBookingPayload([
        'email' => null,
        'phone' => '+63 917 111 2222',
        'special_requests' => "Late check-in\nlate   check-in\n\n  Extra pillow  ",
    ]))->assertCreated();

    $reservation = DB::table('reservations')->where('id', $response->json('data.id'))->first(['special_requests', 'guest_history_reviewed_at', 'special_requests_reviewed_at']);

    expect($reservation->special_requests)->toBe("Late check-in\nExtra pillow")
        ->and($reservation->guest_history_reviewed_at)->not->toBeNull()
        ->and($reservation->special_requests_reviewed_at)->not->toBeNull();

    expect(DB::table('guests')->where('id', DB::table('reservations')->where('id', $response->json('data.id'))->value('guest_id'))->first())
        ->phone->toBe('+639171112222');
});

it('records a special request review and clears it when the text changes', function () {
    $reservationId = bfStay(['special_requests' => 'High floor', 'special_requests_reviewed_at' => now()]);
    Sanctum::actingAs($this->desk);

    $this->patchJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}/special-requests", [
        'special_requests' => 'High floor', 'reviewed' => true,
    ])->assertOk()->assertJsonPath('data.reviewed', true);

    $this->patchJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}/special-requests", [
        'special_requests' => 'High floor and a crib',
    ])->assertOk()->assertJsonPath('data.reviewed', false);

    expect(DB::table('reservations')->where('id', $reservationId)->first())
        ->special_requests_reviewed_at->toBeNull()
        ->special_requests_reviewed_by_id->toBeNull();
});

it('separates no special requests from requests that were never reviewed', function () {
    $reservationId = bfStay();
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}")
        ->assertOk()
        ->assertJsonPath('data.special_requests_reviewed', false);

    $this->patchJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}/special-requests", [
        'special_requests' => null, 'reviewed' => true,
    ])->assertOk()->assertJsonPath('data.reviewed', true)->assertJsonPath('data.special_requests', null);

    $this->getJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}")
        ->assertJsonPath('data.special_requests_reviewed', true);
});

it('records a confirmation to the guest, and asks for a new one when the booking details change', function () {
    $reservationId = bfStay();
    DB::table('guests')->where('id', DB::table('reservations')->where('id', $reservationId)->value('guest_id'))->update(['phone' => '639171112222']);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}/confirmations", ['method' => 'Phone'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('issued');

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}/confirmations", ['method' => 'Phone', 'issued' => true])
        ->assertCreated()
        ->assertJsonPath('data.method', 'Phone');

    expect(DB::table('reservation_confirmations')->where('reservation_id', $reservationId)->count())->toBe(1);
    $this->assertDatabaseHas('audit_logs', ['event' => 'reservation.confirmation_recorded', 'property_id' => $this->hotel->id]);

    $file = $this->getJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}")->json('data.booking_file');
    expect($file['missing'])->not->toContain('guest_confirmation')->not->toContain('reconfirmation');

    DB::table('reservations')->where('id', $reservationId)->update(['amount_after_tax' => 3000]);

    $file = $this->getJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}")->json('data.booking_file');
    expect($file['missing'])->toContain('reconfirmation');

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}/confirmations", ['method' => 'Printed and handed over', 'issued' => true, 'note' => 'Reprinted'])
        ->assertCreated();

    expect(DB::table('reservation_confirmations')->where('reservation_id', $reservationId)->count())->toBe(2);

    $file = $this->getJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}")->json('data.booking_file');
    expect($file['missing'])->not->toContain('reconfirmation');
});

it('refuses a confirmation for a cancelled booking or a booking of another hotel', function () {
    $cancelled = bfStay(['status' => 'Cancelled']);
    $foreign = bfStay(['property_id' => $this->otherHotel->id]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$cancelled}/confirmations", ['method' => 'Phone', 'issued' => true])
        ->assertUnprocessable();

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$foreign}/confirmations", ['method' => 'Phone', 'issued' => true])
        ->assertNotFound();

    $this->assertDatabaseCount('reservation_confirmations', 0);
});

it('lists incomplete booking files and leaves out files that are complete', function () {
    $incomplete = bfStay(['code' => 'RES-2026-00010']);
    bfStay(['code' => 'RES-2026-00011', 'status' => 'Cancelled']);
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/reservations?file=incomplete")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ref', 'RES-2026-00010')
        ->assertJsonPath('data.0.file.complete', false);

    expect($incomplete)->toBeInt();
});

it('shows a returning guest the stays of this hotel only, without contact details', function () {
    $completed = bfStay(['status' => 'Checked Out', 'special_requests' => 'High floor', 'check_in_date' => '2026-11-01', 'check_out_date' => '2026-11-03']);
    $guestId = DB::table('reservations')->where('id', $completed)->value('guest_id');
    bfStay(['guest_id' => $guestId, 'status' => 'Confirmed', 'check_in_date' => '2026-12-20', 'check_out_date' => '2026-12-21']);
    bfStay(['guest_id' => $guestId, 'status' => 'Cancelled']);
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/guests/{$guestId}/booking-history")
        ->assertOk()
        ->assertJsonPath('data.counts.completed_stays', 1)
        ->assertJsonPath('data.counts.upcoming', 1)
        ->assertJsonPath('data.counts.cancelled', 1)
        ->assertJsonPath('data.last_completed_stay', '2026-11-01')
        ->assertJsonPath('data.recent_special_requests.0', 'High floor')
        ->assertJsonMissingPath('data.phone')
        ->assertJsonMissingPath('data.email');
});

it('does not show a guest history to another hotel', function () {
    $foreign = bfStay(['property_id' => $this->otherHotel->id]);
    $guestId = DB::table('reservations')->where('id', $foreign)->value('guest_id');
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/guests/{$guestId}/booking-history")->assertNotFound();
});

it('saves the first and last name apart and makes the full name from them', function () {
    Sanctum::actingAs($this->desk);

    $id = $this->postJson("/api/properties/{$this->hotel->id}/reservations", bfBookingPayload(['guest_name' => null, 'first_name' => '  Juan  Carlos ', 'last_name' => 'Dela Cruz', 'phone' => '09171230001']))->assertCreated()->json('data.id');

    $stay = DB::table('reservations')->where('id', $id)->first();
    expect($stay->guest_name)->toBe('Juan Carlos Dela Cruz')
        ->and(DB::table('guests')->where('id', $stay->guest_id)->first())->first_name->toBe('Juan Carlos')->last_name->toBe('Dela Cruz')->full_name->toBe('Juan Carlos Dela Cruz');

    $this->getJson("/api/properties/{$this->hotel->id}/guests/lookup?phone=09171230001")->assertJsonPath('data.0.first_name', 'Juan Carlos')->assertJsonPath('data.0.last_name', 'Dela Cruz');
});

it('accepts a guest with one name and refuses a booking with none', function () {
    Sanctum::actingAs($this->desk);
    $url = "/api/properties/{$this->hotel->id}/reservations";

    $id = $this->postJson($url, bfBookingPayload(['guest_name' => null, 'first_name' => 'Loren', 'last_name' => null]))->assertCreated()->json('data.id');
    expect(DB::table('reservations')->where('id', $id)->value('guest_name'))->toBe('Loren');

    $this->postJson($url, bfBookingPayload(['guest_name' => null, 'first_name' => ' ', 'last_name' => 'Cruz']))->assertUnprocessable()->assertJsonValidationErrors('guest_name');
});

it('recognises a returning guest saved under one name field, and fills in the split', function () {
    Sanctum::actingAs($this->desk);
    $url = "/api/properties/{$this->hotel->id}/reservations";
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_type_id' => $this->type->id, 'room_number' => '990', 'housekeeping_status' => 'Clean', 'created_at' => now(), 'updated_at' => now()]);

    $first = $this->postJson($url, bfBookingPayload(['guest_name' => 'Ana Dela Cruz', 'phone' => '09171230002']))->assertCreated()->json('data.id');
    $second = $this->postJson($url, bfBookingPayload(['guest_name' => null, 'first_name' => 'Ana', 'last_name' => 'Dela Cruz', 'phone' => '09171230002']))->assertCreated()->json('data.id');

    $guests = DB::table('reservations')->whereIn('id', [$first, $second])->pluck('guest_id')->unique();
    expect($guests)->toHaveCount(1)
        ->and(DB::table('guests')->where('id', $guests->first())->first())->first_name->toBe('Ana')->last_name->toBe('Dela Cruz');
});
