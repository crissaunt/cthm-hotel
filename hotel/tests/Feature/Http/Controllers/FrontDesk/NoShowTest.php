<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Support\Folio\Deposits;
use App\Support\Folio\Folios;
use App\Support\Folio\Ledger;
use App\Support\Money;
use App\Support\RoomAvailability;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;
use Tests\Support\Finance;

/*
 * Phase 5 acceptance: no-show with guarantee rules, cutoff, the charge at the booking's own rate, and settlement kept open.
 */

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update([
        'business_date' => '2026-12-15', 'no_show_charge' => 'First Night', 'no_show_timing' => 'At audit for arrival date', 'waive_no_show_fee_for_ota' => true,
    ]);
    $this->hotel->refresh();
    $this->otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));

    $this->auditor = Access::userWith(['front_desk.view', 'night_audit.close', 'reservations.amend']);
    $this->auditor->properties()->attach($this->hotel);
    $this->manager = Access::userWith(['front_desk.view', 'night_audit.close', 'reservations.override_fee']);
    $this->manager->properties()->attach($this->hotel);

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500, 'tax_percent' => 12]);
    Finance::taxCodes($this->hotel->id, ['T-NS' => ['No-show Fee', 12], 'T-ROOM' => ['Room', 12]]);
    $this->base = "/api/properties/{$this->hotel->id}/reservations";
});

/**
 * A confirmed two-night stay arriving on the business date, first night 3,000 and second 2,000 before VAT.
 */
function nsBooking(array $attributes = []): int
{
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Ben', 'full_name' => 'Ben Tan', 'created_at' => now(), 'updated_at' => now()]);
    $id = DB::table('reservations')->insertGetId(array_merge([
        'code' => 'RES-'.str()->random(6), 'property_id' => test()->hotel->id, 'guest_id' => $guestId, 'guest_name' => 'Ben Tan',
        'status' => 'Confirmed', 'room_type_id' => test()->type->id, 'check_in_date' => '2026-12-15', 'check_out_date' => '2026-12-17',
        'nights' => 2, 'adults' => 1, 'amount_before_tax' => 5000, 'tax_amount' => 600, 'amount_after_tax' => 5600, 'advance_paid' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ], $attributes));
    DB::table('reservation_night_rates')->insert([
        ['reservation_id' => $id, 'idx' => 0, 'stay_date' => '2026-12-15', 'rate' => 3000, 'gst_rate' => 12, 'created_at' => now(), 'updated_at' => now()],
        ['reservation_id' => $id, 'idx' => 1, 'stay_date' => '2026-12-16', 'rate' => 2000, 'gst_rate' => 12, 'created_at' => now(), 'updated_at' => now()],
    ]);

    return $id;
}

function nsAdvance(int $id, int $cents): object
{
    app(Folios::class)->openMissing(test()->hotel, [$id]);
    $ledger = app(Ledger::class);
    $folio = $ledger->lockOpenFolio(test()->hotel, (int) DB::table('folios')->where('reservation_id', $id)->value('id'));
    $ledger->recordPayment(test()->hotel, $folio, 'Advance', 'Cash', $cents, null, 'advance:'.$id, null);
    $ledger->recalculate((int) $folio->id);

    return $folio;
}

it('charges nothing without a guarantee, even with a company billing arrangement on the booking', function () {
    $companyId = DB::table('corporate_accounts')->insertGetId(['company_name' => 'Acme Corp', 'credit_allowed' => true, 'created_at' => now(), 'updated_at' => now()]);
    $id = nsBooking(['payment_arrangement' => 'Bill to company', 'company_id' => $companyId]);
    Sanctum::actingAs($this->auditor);

    $this->getJson("{$this->base}/{$id}/no-show-quote")->assertOk()->assertJsonPath('data.guarantee', null)->assertJsonPath('data.fee.total', 0);
    $this->postJson("{$this->base}/{$id}/no-show")->assertOk()->assertJsonPath('data.status', 'No Show')->assertJsonPath('data.fee', 0);

    expect(DB::table('folio_charges')->count())->toBe(0);
});

it('treats a booking with neither money nor written proof as not guaranteed', function () {
    $id = nsBooking();
    Sanctum::actingAs($this->auditor);

    $this->getJson("{$this->base}/{$id}/no-show-quote")->assertOk()->assertJsonPath('data.guarantee', null)->assertJsonPath('data.fee.total', 0);
    $this->postJson("{$this->base}/{$id}/no-show")->assertOk()->assertJsonPath('data.status', 'No Show')->assertJsonPath('data.fee', 0);
    expect(DB::table('folio_charges')->count())->toBe(0);
});

it('charges a guaranteed booking its own first night with VAT from the No-show Fee code, and needs the quote', function () {
    $id = nsBooking();
    Sanctum::actingAs($this->auditor);
    $this->postJson("{$this->base}/{$id}/guarantee", ['type' => 'Company guarantee letter', 'reference' => 'ACME-LTR-0042'])->assertOk();

    $quote = $this->getJson("{$this->base}/{$id}/no-show-quote")->assertOk()
        ->assertJsonPath('data.guarantee', 'Company guarantee letter')
        ->assertJsonPath('data.fee.net', 3000)->assertJsonPath('data.fee.vat', 360)->assertJsonPath('data.fee.total', 3360)->json('data');

    $this->postJson("{$this->base}/{$id}/no-show")->assertUnprocessable()->assertJsonValidationErrors('quote_token');
    $this->postJson("{$this->base}/{$id}/no-show", ['quote_token' => $quote['quote_token']])->assertOk()
        ->assertJsonPath('data.fee', 3360)->assertJsonPath('data.folio.status', 'Open')->assertJsonPath('data.folio.balance', 3360);

    $charge = DB::table('folio_charges')->where('charge_type', 'No-show Fee')->sole();
    expect(Money::cents($charge->amount))->toBe(300000)->and(Money::cents($charge->gst_amount))->toBe(36000)
        ->and((int) DB::table('reservations')->where('id', $id)->value('no_show_fee_charge_id'))->toBe((int) $charge->id);
});

it('takes the charge from an advance already paid, closing the folio only when nothing is owed either way', function () {
    $id = nsBooking();
    $folio = nsAdvance($id, 336000);
    Sanctum::actingAs($this->auditor);

    $quote = $this->getJson("{$this->base}/{$id}/no-show-quote")->assertOk()->assertJsonPath('data.guarantee', 'advance paid')->json('data');
    $this->postJson("{$this->base}/{$id}/no-show", ['quote_token' => $quote['quote_token']])->assertOk()
        ->assertJsonPath('data.folio.status', 'Closed')->assertJsonPath('data.folio.balance', 0);

    $over = nsBooking();
    nsAdvance($over, 500000);
    $quote = $this->getJson("{$this->base}/{$over}/no-show-quote")->assertOk()->assertJsonPath('data.refund_due', 1640)->json('data');
    $this->postJson("{$this->base}/{$over}/no-show", ['quote_token' => $quote['quote_token']])->assertOk()->assertJsonPath('data.folio.status', 'Open');
    expect(DB::table('folio_payments')->where('folio_id', $folio->id)->count())->toBe(1);
});

it('counts a security deposit held as a guarantee', function () {
    $id = nsBooking();
    $reservation = DB::table('reservations')->find($id);
    app(Folios::class)->openMissing($this->hotel, [$id]);
    DB::transaction(fn () => app(Deposits::class)->collect($this->hotel, $reservation, 100000, ['mode' => 'Cash', 'user_id' => null, 'key' => 'dep-1']));
    Sanctum::actingAs($this->auditor);

    $this->getJson("{$this->base}/{$id}/no-show-quote")->assertOk()->assertJsonPath('data.guarantee', 'deposit held')->assertJsonPath('data.fee.total', 3360);
});

it('charges the whole stay when the hotel says so, and nothing for OTA bookings the hotel waives', function () {
    DB::table('properties')->where('id', $this->hotel->id)->update(['no_show_charge' => 'Full Stay']);
    $id = nsBooking(['guarantee_type' => 'Card pre-authorisation', 'guarantee_reference' => 'AUTH 774411']);
    $ota = nsBooking(['source' => 'OTA', 'guarantee_type' => 'Travel agent voucher', 'guarantee_reference' => 'V-1']);
    Sanctum::actingAs($this->auditor);

    $this->getJson("{$this->base}/{$id}/no-show-quote")->assertOk()->assertJsonPath('data.fee.total', 5600);
    $this->getJson("{$this->base}/{$ota}/no-show-quote")->assertOk()->assertJsonPath('data.fee.total', 0);
});

it('follows the hotel\'s cutoff: from the arrival date, or only the day after', function () {
    $id = nsBooking();
    $future = nsBooking(['check_in_date' => '2026-12-16', 'check_out_date' => '2026-12-18']);
    Sanctum::actingAs($this->auditor);

    $this->getJson("{$this->base}/{$future}/no-show-quote")->assertUnprocessable()->assertJsonValidationErrors('check_in_date');
    $this->getJson("{$this->base}/{$id}/no-show-quote")->assertOk();

    DB::table('properties')->where('id', $this->hotel->id)->update(['no_show_timing' => 'One day later']);
    $this->postJson("{$this->base}/{$id}/no-show")->assertUnprocessable()->assertJsonValidationErrors('check_in_date');
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-16']);
    $this->postJson("{$this->base}/{$id}/no-show")->assertOk();
});

it('refuses to work out a charge without a No-show Fee code, and marks nothing', function () {
    DB::table('transaction_codes')->where('charge_type', 'No-show Fee')->delete();
    $id = nsBooking(['guarantee_type' => 'Card pre-authorisation', 'guarantee_reference' => 'AUTH 1']);
    Sanctum::actingAs($this->auditor);

    $this->postJson("{$this->base}/{$id}/no-show", ['quote_token' => 'x'])->assertUnprocessable();
    expect(DB::table('reservations')->where('id', $id)->value('status'))->toBe('Confirmed');
});

it('posts the charge once when the same no-show is sent twice, and refuses a second no-show', function () {
    $id = nsBooking(['guarantee_type' => 'Card pre-authorisation', 'guarantee_reference' => 'AUTH 2']);
    Sanctum::actingAs($this->auditor);
    $quote = $this->getJson("{$this->base}/{$id}/no-show-quote")->json('data');

    $this->postJson("{$this->base}/{$id}/no-show", ['quote_token' => $quote['quote_token']], ['Idempotency-Key' => 'ns-1'])->assertOk();
    $this->postJson("{$this->base}/{$id}/no-show", ['quote_token' => $quote['quote_token']], ['Idempotency-Key' => 'ns-1'])->assertOk()->assertJsonPath('data.fee', 3360);
    $this->postJson("{$this->base}/{$id}/no-show", ['quote_token' => $quote['quote_token']], ['Idempotency-Key' => 'ns-2'])->assertUnprocessable()->assertJsonValidationErrors('status');

    expect(DB::table('folio_charges')->where('charge_type', 'No-show Fee')->count())->toBe(1);
});

it('lets only staff allowed to override change the charge, with a reason on record', function () {
    $id = nsBooking(['guarantee_type' => 'Card pre-authorisation', 'guarantee_reference' => 'AUTH 3']);
    Sanctum::actingAs($this->auditor);
    $quote = $this->getJson("{$this->base}/{$id}/no-show-quote")->json('data');
    $this->postJson("{$this->base}/{$id}/no-show", ['quote_token' => $quote['quote_token'], 'override_fee' => 0, 'override_reason' => 'Flight cancelled'])
        ->assertUnprocessable()->assertJsonValidationErrors('override_fee');

    Sanctum::actingAs($this->manager);
    $this->postJson("{$this->base}/{$id}/no-show", ['quote_token' => $quote['quote_token'], 'override_fee' => 0])->assertUnprocessable()->assertJsonValidationErrors('override_reason');
    $this->postJson("{$this->base}/{$id}/no-show", ['quote_token' => $quote['quote_token'], 'override_fee' => 0, 'override_reason' => 'Flight cancelled'])->assertOk()->assertJsonPath('data.fee', 0);

    $entry = collect($this->getJson("{$this->base}/{$id}/history")->json('data'))->firstWhere('action', 'no_show');
    expect($entry['related']['override_reason'])->toBe('Flight cancelled')->and($entry['related']['quoted_fee'])->toBe('3000.00')
        ->and(DB::table('folio_charges')->count())->toBe(0);
});

it('releases the room for other bookings once marked no-show', function () {
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '101', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    $id = nsBooking();
    Sanctum::actingAs($this->auditor);
    $free = fn (): int => app(RoomAvailability::class)->freeRooms($this->hotel, $this->type->id, '2026-12-16', '2026-12-17');

    expect($free())->toBe(0);
    $this->postJson("{$this->base}/{$id}/no-show")->assertOk();
    expect($free())->toBe(1);
});

it('records a guarantee reference but never a card number', function () {
    $id = nsBooking();
    Sanctum::actingAs($this->auditor);

    $this->postJson("{$this->base}/{$id}/guarantee", ['type' => 'Card pre-authorisation', 'reference' => '4111 1111 1111 1111'])->assertUnprocessable()->assertJsonValidationErrors('reference');
    $this->postJson("{$this->base}/{$id}/guarantee", ['type' => 'Cash in hand', 'reference' => 'ABC'])->assertUnprocessable()->assertJsonValidationErrors('type');
    $this->postJson("{$this->base}/{$id}/guarantee", ['type' => 'Card pre-authorisation', 'reference' => 'AUTH 998877'])->assertOk();

    expect(DB::table('reservation_changes')->where('reservation_id', $id)->where('action', 'guaranteed')->count())->toBe(1);

    Sanctum::actingAs($this->manager);
    $this->postJson("{$this->base}/{$id}/guarantee", ['type' => 'Card pre-authorisation', 'reference' => 'AUTH 1'])->assertForbidden();
    $this->getJson("/api/properties/{$this->otherHotel->id}/reservations/{$id}/no-show-quote")->assertForbidden();
});
