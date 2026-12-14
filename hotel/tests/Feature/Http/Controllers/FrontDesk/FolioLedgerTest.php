<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Support\Folio\Folios;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;
use Tests\Support\Finance;

/*
 * Phase 1 acceptance: the folio ledger, VAT from transaction codes, corrections, refunds and their permissions.
 */

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);
    $this->otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));

    $this->cashier = Access::userWith(['front_desk.view', 'folio.post', 'folio.refund', 'folio.adjust']);
    $this->cashier->properties()->attach($this->hotel);

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    Finance::taxCodes($this->hotel->id);

    $this->base = "/api/properties/{$this->hotel->id}";
});

/**
 * A checked-in stay with an open folio. Returns the folio id.
 */
function ledgerFolio(array $stay = []): int
{
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Ana', 'full_name' => 'Ana Reyes', 'created_at' => now(), 'updated_at' => now()]);
    $reservationId = DB::table('reservations')->insertGetId(array_merge([
        'code' => 'RES-'.str()->random(8), 'property_id' => test()->hotel->id, 'guest_id' => $guestId, 'guest_name' => 'Ana Reyes',
        'status' => 'Checked In', 'room_type_id' => test()->type->id, 'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12',
        'nights' => 2, 'adults' => 1, 'amount_before_tax' => 5000, 'tax_amount' => 600, 'amount_after_tax' => 5600, 'advance_paid' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ], $stay));

    app(Folios::class)->openMissing(test()->hotel, [$reservationId]);

    return (int) DB::table('folios')->where('reservation_id', $reservationId)->value('id');
}

function closeBusinessDay(string $to): void
{
    DB::table('properties')->where('id', test()->hotel->id)->update(['business_date' => $to]);
}

it('adds VAT on top for a tax-exclusive code and stores the rate, amount and code on the charge', function () {
    $folioId = ledgerFolio();
    Sanctum::actingAs($this->cashier);

    $this->postJson("{$this->base}/folios/{$folioId}/charges", ['charge_type' => 'Minibar', 'description' => 'Water', 'amount' => '500'])
        ->assertCreated()
        ->assertJsonPath('data.totals.charges', 500)
        ->assertJsonPath('data.totals.tax', 60)
        ->assertJsonPath('data.totals.balance', 560)
        ->assertJsonPath('data.charges.0.vat_rate', 12)
        ->assertJsonPath('data.charges.0.tax_inclusive', false);

    expect(DB::table('folio_charges')->first())
        ->transaction_code_id->toBe(DB::table('transaction_codes')->where('charge_type', 'Minibar')->value('id'))
        ->posted_by_id->toBe($this->cashier->id);
});

it('takes VAT out of the amount for a tax-inclusive code, so the guest pays exactly what was entered', function () {
    DB::table('transaction_codes')->where('charge_type', 'Laundry')->update(['tax_inclusive' => true]);
    $folioId = ledgerFolio();
    Sanctum::actingAs($this->cashier);

    $this->postJson("{$this->base}/folios/{$folioId}/charges", ['charge_type' => 'Laundry', 'description' => 'Shirts', 'amount' => '1000'])
        ->assertCreated()
        ->assertJsonPath('data.totals.charges', 892.86)
        ->assertJsonPath('data.totals.tax', 107.14)
        ->assertJsonPath('data.totals.grand_total', 1000);
});

it('refuses a charge whose type has no transaction code, a disabled code or two codes, instead of charging zero tax', function () {
    $folioId = ledgerFolio();
    Sanctum::actingAs($this->cashier);

    $this->postJson("{$this->base}/folios/{$folioId}/charges", ['charge_type' => 'Spa', 'description' => 'Massage', 'amount' => 1500])
        ->assertUnprocessable()->assertJsonValidationErrors('charge_type');

    DB::table('transaction_codes')->where('charge_type', 'Minibar')->update(['disabled' => true]);
    $this->postJson("{$this->base}/folios/{$folioId}/charges", ['charge_type' => 'Minibar', 'description' => 'Soda', 'amount' => 100])
        ->assertUnprocessable()->assertJsonValidationErrors('charge_type');

    Finance::taxCodes($this->hotel->id, ['T-FNB2' => ['Food & Beverage', 5]]);
    $this->postJson("{$this->base}/folios/{$folioId}/charges", ['charge_type' => 'Food & Beverage', 'description' => 'Lunch', 'amount' => 100])
        ->assertUnprocessable()->assertJsonValidationErrors('charge_type');

    expect(DB::table('folio_charges')->count())->toBe(0);
});

it('charges zero VAT only when the code explicitly says 0%', function () {
    Finance::taxCodes($this->hotel->id, ['T-TAXI' => ['Taxi', 0]]);
    $folioId = ledgerFolio();
    Sanctum::actingAs($this->cashier);

    $this->postJson("{$this->base}/folios/{$folioId}/charges", ['charge_type' => 'Taxi', 'description' => 'Airport', 'amount' => 800])
        ->assertCreated()->assertJsonPath('data.totals.tax', 0)->assertJsonPath('data.totals.balance', 800);
});

it('keeps the VAT already charged when the code rate changes later', function () {
    $folioId = ledgerFolio();
    Sanctum::actingAs($this->cashier);

    $this->postJson("{$this->base}/folios/{$folioId}/charges", ['charge_type' => 'Minibar', 'description' => 'Water', 'amount' => 500])->assertCreated();
    DB::table('transaction_codes')->where('charge_type', 'Minibar')->update(['default_tax_rate' => 20]);
    $this->postJson("{$this->base}/folios/{$folioId}/charges", ['charge_type' => 'Minibar', 'description' => 'Juice', 'amount' => 500])->assertCreated();

    expect(DB::table('folio_charges')->orderBy('id')->pluck('gst_amount')->map(fn ($v) => (float) $v)->all())->toBe([60.0, 100.0])
        ->and((float) DB::table('folios')->where('id', $folioId)->value('balance'))->toBe(1160.0);

    // An adjustment against the first charge uses that charge's own 12%, not today's 20%.
    $chargeId = DB::table('folio_charges')->orderBy('id')->value('id');
    $this->postJson("{$this->base}/folios/{$folioId}/charges/{$chargeId}/adjust", ['amount' => 100, 'reason' => 'Bottle was open'])
        ->assertCreated()->assertJsonPath('data.totals.balance', 1048);
});

it('sums money exactly in centavos, with no float drift', function () {
    $folioId = ledgerFolio();
    Sanctum::actingAs($this->cashier);

    foreach (range(1, 10) as $i) {
        $this->postJson("{$this->base}/folios/{$folioId}/payments", ['mode' => 'Cash', 'amount' => '0.10', 'payment_kind' => 'Advance'])->assertCreated();
    }

    $this->postJson("{$this->base}/folios/{$folioId}/charges", ['charge_type' => 'Misc', 'description' => 'Fee', 'amount' => '0.89'])
        ->assertCreated()
        ->assertJsonPath('data.totals.grand_total', 1)
        ->assertJsonPath('data.totals.payments', 1)
        ->assertJsonPath('data.totals.balance', 0);

    expect(DB::table('folios')->where('id', $folioId)->value('balance'))->toEqual('0.00');
});

it('refuses amounts with more than two decimals, and a security deposit recorded as a payment', function () {
    $folioId = ledgerFolio();
    Sanctum::actingAs($this->cashier);

    $this->postJson("{$this->base}/folios/{$folioId}/payments", ['mode' => 'Cash', 'amount' => '10.005'])
        ->assertUnprocessable()->assertJsonValidationErrors('amount');
    $this->postJson("{$this->base}/folios/{$folioId}/payments", ['mode' => 'Cash', 'amount' => 100, 'payment_kind' => 'Security Deposit'])
        ->assertUnprocessable()->assertJsonValidationErrors('payment_kind');
    $this->postJson("{$this->base}/folios/{$folioId}/payments", ['mode' => 'GCash', 'amount' => 100])
        ->assertUnprocessable()->assertJsonValidationErrors('reference');
});

it('records a repeated payment request once, and refuses the same key for a different amount', function () {
    $folioId = ledgerFolio();
    Sanctum::actingAs($this->cashier);

    $headers = ['Idempotency-Key' => 'pay-123'];
    $this->postJson("{$this->base}/folios/{$folioId}/payments", ['mode' => 'Cash', 'amount' => 1000], $headers)->assertCreated();
    $this->postJson("{$this->base}/folios/{$folioId}/payments", ['mode' => 'Cash', 'amount' => 1000], $headers)->assertCreated()
        ->assertJsonPath('data.totals.payments', 1000);
    $this->postJson("{$this->base}/folios/{$folioId}/payments", ['mode' => 'Cash', 'amount' => 999], $headers)
        ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');

    expect(DB::table('folio_payments')->count())->toBe(1);
});

it('voids a payment on the day it was taken and keeps the original, marked voided', function () {
    $folioId = ledgerFolio();
    Sanctum::actingAs($this->cashier);

    $paymentId = $this->postJson("{$this->base}/folios/{$folioId}/payments", ['mode' => 'Cash', 'amount' => 1000])->json('data.payments.0.id');

    $this->postJson("{$this->base}/folios/{$folioId}/payments/{$paymentId}/reverse", ['reason' => 'Typed 1000 instead of 100'])
        ->assertCreated()
        ->assertJsonPath('data.totals.payments', 0)
        ->assertJsonPath('data.payments.0.voided', true)
        ->assertJsonPath('data.payments.0.undone', true)
        ->assertJsonPath('data.payments.1.kind', 'Void')
        ->assertJsonPath('data.payments.1.amount', -1000)
        ->assertJsonPath('data.payments.1.corrects', $paymentId);

    $this->postJson("{$this->base}/folios/{$folioId}/payments/{$paymentId}/reverse", ['reason' => 'Again'])
        ->assertUnprocessable()->assertJsonValidationErrors('payment');

    $voidId = DB::table('folio_payments')->where('payment_kind', 'Void')->value('id');
    $this->postJson("{$this->base}/folios/{$folioId}/payments/{$voidId}/reverse", ['reason' => 'Undo the undo'])
        ->assertUnprocessable()->assertJsonValidationErrors('payment');

    expect(DB::table('folio_payments')->count())->toBe(2);
});

it('reverses a payment from a closed day with a new row dated today, leaving the original untouched', function () {
    $folioId = ledgerFolio();
    Sanctum::actingAs($this->cashier);

    $paymentId = $this->postJson("{$this->base}/folios/{$folioId}/payments", ['mode' => 'Card', 'amount' => 2000, 'reference' => 'A1'])->json('data.payments.0.id');
    closeBusinessDay('2026-12-12');

    $this->postJson("{$this->base}/folios/{$folioId}/payments/{$paymentId}/reverse", ['reason' => 'Card was declined after the fact'])
        ->assertCreated()
        ->assertJsonPath('data.payments.1.kind', 'Reversal')
        ->assertJsonPath('data.payments.1.date', '2026-12-12')
        ->assertJsonPath('data.payments.0.voided', false)
        ->assertJsonPath('data.payments.0.date', '2026-12-11')
        ->assertJsonPath('data.totals.payments', 0);
});

it('voids a charge the same day, reverses it after, and nets any adjustment already made', function () {
    $folioId = ledgerFolio();
    Sanctum::actingAs($this->cashier);

    $first = $this->postJson("{$this->base}/folios/{$folioId}/charges", ['charge_type' => 'Minibar', 'description' => 'Wrong room', 'amount' => 500])->json('data.charges.0.id');
    $this->postJson("{$this->base}/folios/{$folioId}/charges/{$first}/reverse", ['reason' => 'Posted to the wrong room'])
        ->assertCreated()->assertJsonPath('data.totals.balance', 0)->assertJsonPath('data.charges.1.entry', 'Void');

    $second = $this->postJson("{$this->base}/folios/{$folioId}/charges", ['charge_type' => 'Minibar', 'description' => 'Snacks', 'amount' => 1000])->json('data.charges.2.id');
    $this->postJson("{$this->base}/folios/{$folioId}/charges/{$second}/adjust", ['amount' => 200, 'reason' => 'Expired item'])
        ->assertCreated()->assertJsonPath('data.totals.balance', 896);
    $this->postJson("{$this->base}/folios/{$folioId}/charges/{$second}/adjust", ['amount' => 900, 'reason' => 'Too much'])
        ->assertUnprocessable()->assertJsonValidationErrors('amount');

    closeBusinessDay('2026-12-12');
    $this->postJson("{$this->base}/folios/{$folioId}/charges/{$second}/reverse", ['reason' => 'Guest never had them'])
        ->assertCreated()->assertJsonPath('data.totals.balance', 0);
    expect(DB::table('folio_charges')->where('reverses_charge_id', $second)->value('entry_kind'))->toBe('Reversal');
});

it('refunds only money the guest overpaid, only once, and only after it was returned', function () {
    $folioId = ledgerFolio();
    Sanctum::actingAs($this->cashier);

    $this->postJson("{$this->base}/folios/{$folioId}/charges", ['charge_type' => 'Misc', 'description' => 'Stay', 'amount' => 1000])->assertCreated();
    $this->postJson("{$this->base}/folios/{$folioId}/payments", ['mode' => 'Cash', 'amount' => 1500])->assertCreated()
        ->assertJsonPath('data.totals.balance', -380);

    $this->postJson("{$this->base}/folios/{$folioId}/refunds", ['mode' => 'Cash', 'amount' => 380, 'reason' => 'Change'])
        ->assertUnprocessable()->assertJsonValidationErrors('money_returned');
    $this->postJson("{$this->base}/folios/{$folioId}/refunds", ['mode' => 'Cash', 'amount' => 381, 'reason' => 'Change', 'money_returned' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('amount');

    $refund = ['mode' => 'Cash', 'amount' => 380, 'reason' => 'Change', 'money_returned' => true];
    $this->postJson("{$this->base}/folios/{$folioId}/refunds", $refund, ['Idempotency-Key' => 'r-1'])->assertCreated()
        ->assertJsonPath('data.totals.balance', 0)
        ->assertJsonPath('data.payments.1.kind', 'Refund')
        ->assertJsonPath('data.payments.1.amount', -380);
    $this->postJson("{$this->base}/folios/{$folioId}/refunds", $refund, ['Idempotency-Key' => 'r-1'])->assertCreated();
    $this->postJson("{$this->base}/folios/{$folioId}/refunds", $refund, ['Idempotency-Key' => 'r-2'])
        ->assertUnprocessable()->assertJsonValidationErrors('amount');

    expect(DB::table('folio_payments')->where('payment_kind', 'Refund')->count())->toBe(1);

    // A refund recorded in error is undone once, which gives the guest the credit back.
    $refundId = DB::table('folio_payments')->where('payment_kind', 'Refund')->value('id');
    $this->postJson("{$this->base}/folios/{$folioId}/payments/{$refundId}/reverse", ['reason' => 'Guest left before the cash was handed over'])
        ->assertCreated()->assertJsonPath('data.totals.balance', -380)->assertJsonPath('data.payments.2.amount', 380);
});

it('refuses ledger writes on a closed folio', function () {
    $folioId = ledgerFolio();
    DB::table('folios')->where('id', $folioId)->update(['status' => 'Closed']);
    Sanctum::actingAs($this->cashier);

    $this->postJson("{$this->base}/folios/{$folioId}/payments", ['mode' => 'Cash', 'amount' => 10])
        ->assertUnprocessable()->assertJsonValidationErrors('folio');
});

it('needs the right permission for each kind of folio write', function () {
    $folioId = ledgerFolio();
    $viewer = Access::userWith(['front_desk.view']);
    $viewer->properties()->attach($this->hotel);
    Sanctum::actingAs($viewer);

    $this->getJson("{$this->base}/folios/{$folioId}")->assertOk();
    $this->postJson("{$this->base}/folios/{$folioId}/charges", ['charge_type' => 'Misc', 'description' => 'x', 'amount' => 1])->assertForbidden();
    $this->postJson("{$this->base}/folios/{$folioId}/payments", ['mode' => 'Cash', 'amount' => 1])->assertForbidden();
    $this->postJson("{$this->base}/folios/{$folioId}/refunds", ['mode' => 'Cash', 'amount' => 1])->assertForbidden();
    $this->postJson("{$this->base}/folios/{$folioId}/payments/1/reverse", ['reason' => 'x'])->assertForbidden();
    $this->postJson("{$this->base}/folios/{$folioId}/charges/1/reverse", ['reason' => 'x'])->assertForbidden();
    $this->postJson("{$this->base}/folios/{$folioId}/charges/1/adjust", ['amount' => 1, 'reason' => 'x'])->assertForbidden();

    $poster = Access::userWith(['front_desk.view', 'folio.post']);
    $poster->properties()->attach($this->hotel);
    Sanctum::actingAs($poster);
    $paymentId = $this->postJson("{$this->base}/folios/{$folioId}/payments", ['mode' => 'Cash', 'amount' => 10])->assertCreated()->json('data.payments.0.id');
    $this->postJson("{$this->base}/folios/{$folioId}/payments/{$paymentId}/reverse", ['reason' => 'x'])->assertForbidden();
});

it('keeps each hotel\'s folios and rows apart', function () {
    $folioId = ledgerFolio();
    $otherType = RoomType::forceCreate(['property_id' => $this->otherHotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-X', 'first_name' => 'B', 'full_name' => 'B', 'created_at' => now(), 'updated_at' => now()]);
    $otherStay = DB::table('reservations')->insertGetId(['code' => 'RES-X', 'property_id' => $this->otherHotel->id, 'guest_id' => $guestId, 'room_type_id' => $otherType->id, 'status' => 'Checked In', 'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12', 'created_at' => now(), 'updated_at' => now()]);
    app(Folios::class)->openMissing($this->otherHotel, [$otherStay]);
    $otherFolio = DB::table('folios')->where('reservation_id', $otherStay)->value('id');
    Sanctum::actingAs($this->cashier);

    $this->postJson("{$this->base}/folios/{$otherFolio}/payments", ['mode' => 'Cash', 'amount' => 10])->assertNotFound();
    $this->postJson("{$this->base}/folios/{$otherFolio}/refunds", ['mode' => 'Cash', 'amount' => 10, 'reason' => 'x', 'money_returned' => true])->assertNotFound();

    // A payment of this hotel cannot be reversed through another folio's address.
    $paymentId = $this->postJson("{$this->base}/folios/{$folioId}/payments", ['mode' => 'Cash', 'amount' => 10])->json('data.payments.0.id');
    $secondFolio = ledgerFolio();
    $this->postJson("{$this->base}/folios/{$secondFolio}/payments/{$paymentId}/reverse", ['reason' => 'x'])->assertNotFound();
});

it('keeps the stay\'s advance paid equal to its advances, less any voided or reversed', function () {
    $folioId = ledgerFolio();
    $reservationId = (int) DB::table('folios')->where('id', $folioId)->value('reservation_id');
    Sanctum::actingAs($this->cashier);

    $first = $this->postJson("{$this->base}/folios/{$folioId}/payments", ['mode' => 'Cash', 'amount' => 1000, 'payment_kind' => 'Advance'])->assertCreated()->json('data.payments.0.id');
    $this->postJson("{$this->base}/folios/{$folioId}/payments", ['mode' => 'Cash', 'amount' => 400.10, 'payment_kind' => 'Advance'])->assertCreated();
    $this->postJson("{$this->base}/folios/{$folioId}/payments", ['mode' => 'Cash', 'amount' => 300])->assertCreated();

    expect((float) DB::table('reservations')->where('id', $reservationId)->value('advance_paid'))->toBe(1400.1);

    $this->postJson("{$this->base}/folios/{$folioId}/payments/{$first}/reverse", ['reason' => 'Wrong guest'])->assertCreated();

    expect((float) DB::table('reservations')->where('id', $reservationId)->value('advance_paid'))->toBe(400.1);
});
