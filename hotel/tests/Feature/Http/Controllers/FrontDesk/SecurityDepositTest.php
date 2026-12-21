<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Support\Folio\Folios;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;
use Tests\Support\Finance;

/*
 * Phase 1 acceptance: the security deposit ledger, partial settlement, duplicates, check-out, and the reconciliation
 * of deposits that were recorded as folio payments before the ledger existed.
 */

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11', 'security_deposit_amount' => 5000]);

    $this->desk = Access::userWith(['front_desk.view', 'folio.post', 'folio.refund', 'deposits.collect', 'deposits.settle']);
    $this->desk->properties()->attach($this->hotel);
    $this->manager = Access::userWith(['front_desk.view', 'folio.post', 'folio.adjust', 'deposits.collect', 'deposits.settle', 'deposits.withhold']);
    $this->manager->properties()->attach($this->hotel);

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    Finance::taxCodes($this->hotel->id);
    $this->base = "/api/properties/{$this->hotel->id}";
});

function depositStay(string $status = 'Checked In'): int
{
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Leo', 'full_name' => 'Leo Cruz', 'created_at' => now(), 'updated_at' => now()]);
    $roomId = DB::table('rooms')->insertGetId(['property_id' => test()->hotel->id, 'room_type_id' => test()->type->id, 'room_number' => (string) random_int(100, 999), 'floor' => '1', 'occupancy_status' => 'Occupied', 'housekeeping_status' => 'Clean', 'created_at' => now(), 'updated_at' => now()]);
    $id = DB::table('reservations')->insertGetId([
        'code' => 'RES-'.str()->random(8), 'property_id' => test()->hotel->id, 'guest_id' => $guestId, 'guest_name' => 'Leo Cruz',
        'status' => $status, 'room_type_id' => test()->type->id, 'room_id' => $roomId, 'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-11',
        'nights' => 1, 'adults' => 1, 'amount_before_tax' => 2500, 'tax_amount' => 300, 'amount_after_tax' => 2800, 'advance_paid' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    app(Folios::class)->openMissing(test()->hotel, [$id]);

    return $id;
}

function stayFolio(int $stayId): int
{
    return (int) DB::table('folios')->where('reservation_id', $stayId)->value('id');
}

it('holds a deposit apart: the bill and balance do not change when it is collected', function () {
    $stay = depositStay();
    Sanctum::actingAs($this->desk);

    $this->postJson("{$this->base}/folios/".stayFolio($stay).'/charges', ['charge_type' => 'Minibar', 'description' => 'Water', 'amount' => 500])->assertCreated();
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit", ['mode' => 'Cash', 'amount' => 5000])->assertCreated();

    $this->getJson("{$this->base}/folios/".stayFolio($stay))
        ->assertJsonPath('data.totals.payments', 0)
        ->assertJsonPath('data.totals.balance', 560)
        ->assertJsonPath('data.deposit.held', 5000);
});

it('settles a deposit in parts: part toward the bill, part refunded, never more than is held or owed', function () {
    $stay = depositStay();
    Sanctum::actingAs($this->desk);
    $folio = stayFolio($stay);

    $this->postJson("{$this->base}/folios/{$folio}/charges", ['charge_type' => 'Minibar', 'description' => 'Bar', 'amount' => 1000])->assertCreated();
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit", ['mode' => 'Cash', 'amount' => 3000])->assertCreated();

    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/apply", ['amount' => 1121])
        ->assertUnprocessable()->assertJsonValidationErrors('amount');

    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/apply", ['amount' => 1120])
        ->assertCreated()->assertJsonPath('data.held', 1880)->assertJsonPath('data.applied', 1120);
    expect((float) DB::table('folios')->where('id', $folio)->value('balance'))->toBe(0.0);

    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/refund", ['amount' => 1881, 'mode' => 'Cash', 'money_returned' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('amount');
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/refund", ['amount' => 1000, 'mode' => 'Cash'])
        ->assertUnprocessable()->assertJsonValidationErrors('money_returned');
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/refund", ['amount' => 1000, 'mode' => 'Cash', 'money_returned' => true])
        ->assertCreated()->assertJsonPath('data.held', 880)->assertJsonPath('data.status', 'Held');
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/refund", ['amount' => 880, 'mode' => 'Cash', 'money_returned' => true])
        ->assertCreated()->assertJsonPath('data.held', 0)->assertJsonPath('data.status', 'Settled');

    expect(DB::table('security_deposits')->where('reservation_id', $stay)->first())
        ->collected_amount->toEqual('3000.00')
        ->refunded_amount->toEqual('1880.00')
        ->balance->toEqual('0.00');
});

it('applies or refunds a deposit only once per request key, and refuses the key for a different amount', function () {
    $stay = depositStay();
    Sanctum::actingAs($this->desk);
    $this->postJson("{$this->base}/folios/".stayFolio($stay).'/charges', ['charge_type' => 'Misc', 'description' => 'x', 'amount' => 2000])->assertCreated();
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit", ['mode' => 'Cash', 'amount' => 5000], ['Idempotency-Key' => 'dep-1'])->assertCreated();
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit", ['mode' => 'Cash', 'amount' => 5000], ['Idempotency-Key' => 'dep-1'])->assertOk();

    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/apply", ['amount' => 500], ['Idempotency-Key' => 'ap-1'])->assertCreated();
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/apply", ['amount' => 500], ['Idempotency-Key' => 'ap-1'])->assertCreated()->assertJsonPath('data.held', 4500);
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/apply", ['amount' => 600], ['Idempotency-Key' => 'ap-1'])
        ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');

    expect(DB::table('security_deposit_transactions')->count())->toBe(2)
        ->and(DB::table('folio_payments')->where('payment_kind', 'Deposit Applied')->count())->toBe(1);
});

it('withholds deposit money for damage as a taxed damage charge paid from the deposit', function () {
    $stay = depositStay();
    Sanctum::actingAs($this->manager);
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit", ['mode' => 'Cash', 'amount' => 5000])->assertCreated();

    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/withhold", ['amount' => 1120, 'reason' => 'Broken lamp'])
        ->assertCreated()->assertJsonPath('data.held', 3880)->assertJsonPath('data.withheld', 1120);

    $charge = DB::table('folio_charges')->where('charge_type', 'Stolen / Damaged Items')->first();
    expect($charge)->total->toEqual(1120)->amount->toEqual(1000)->gst_amount->toEqual(120)->tax_inclusive->toBeTruthy()
        ->and((float) DB::table('folios')->where('id', stayFolio($stay))->value('balance'))->toBe(0.0);

    // The damage charge belongs to the deposit entry and is only undone from there.
    $this->postJson("{$this->base}/folios/".stayFolio($stay)."/charges/{$charge->id}/reverse", ['reason' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors('charge');

    Sanctum::actingAs($this->desk);
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/withhold", ['amount' => 100, 'reason' => 'x'])->assertForbidden();
});

it('refuses to withhold when the damage charge has no transaction code', function () {
    DB::table('transaction_codes')->where('charge_type', 'Stolen / Damaged Items')->delete();
    $stay = depositStay();
    Sanctum::actingAs($this->manager);
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit", ['mode' => 'Cash', 'amount' => 5000])->assertCreated();

    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/withhold", ['amount' => 500, 'reason' => 'Stain'])
        ->assertUnprocessable()->assertJsonValidationErrors('charge_type');

    expect(DB::table('security_deposit_transactions')->count())->toBe(1)->and(DB::table('folio_charges')->count())->toBe(0);
});

it('undoes a deposit application once, with its folio credit, and refuses to undo a collection already spent', function () {
    $stay = depositStay();
    Sanctum::actingAs($this->manager);
    $folio = stayFolio($stay);
    $this->postJson("{$this->base}/folios/{$folio}/charges", ['charge_type' => 'Misc', 'description' => 'x', 'amount' => 1000])->assertCreated();
    $collect = $this->postJson("{$this->base}/reservations/{$stay}/security-deposit", ['mode' => 'Cash', 'amount' => 2000])->json('data.transaction_id');
    $apply = $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/apply", ['amount' => 1120])->json('data.transaction_id');

    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/transactions/{$collect}/reverse", ['reason' => 'Wrong guest'])
        ->assertUnprocessable()->assertJsonValidationErrors('amount');

    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/transactions/{$apply}/reverse", ['reason' => 'Guest pays by card instead'])
        ->assertCreated()->assertJsonPath('data.held', 2000)->assertJsonPath('data.applied', 0);
    expect((float) DB::table('folios')->where('id', $folio)->value('balance'))->toBe(1120.0);

    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/transactions/{$apply}/reverse", ['reason' => 'again'])
        ->assertUnprocessable()->assertJsonValidationErrors('transaction');

    // The folio credit came from the deposit, so it cannot be undone from the folio on its own.
    $credit = DB::table('folio_payments')->where('payment_kind', 'Deposit Applied')->value('id');
    $this->postJson("{$this->base}/folios/{$folio}/payments/{$credit}/reverse", ['reason' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors('payment');
});

it('blocks check-out while a deposit is held, and allows it once the deposit is settled', function () {
    $stay = depositStay();
    Sanctum::actingAs($this->desk);
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit", ['mode' => 'Cash', 'amount' => 5000])->assertCreated();

    // A complimentary stay, so there is no room night to settle.
    DB::table('reservations')->where('id', $stay)->update(['amount_before_tax' => 0, 'tax_amount' => 0, 'amount_after_tax' => 0]);
    $this->postJson("{$this->base}/reservations/{$stay}/check-out")
        ->assertUnprocessable()->assertJsonValidationErrors('security_deposit');

    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/refund", ['amount' => 5000, 'mode' => 'Cash', 'money_returned' => true])->assertCreated();
    $this->postJson("{$this->base}/reservations/{$stay}/check-out")->assertOk();

    // A refund after check-out is still allowed: the folio has no deposit money left to block it.
    expect(DB::table('reservations')->where('id', $stay)->value('status'))->toBe('Checked Out');
});

it('needs the deposit permissions, and keeps another hotel\'s stays out of reach', function () {
    $stay = depositStay();
    $viewer = Access::userWith(['front_desk.view']);
    $viewer->properties()->attach($this->hotel);
    Sanctum::actingAs($viewer);

    $this->getJson("{$this->base}/reservations/{$stay}/security-deposit")->assertOk()->assertJsonPath('data.held', 0);
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit", ['mode' => 'Cash', 'amount' => 1])->assertForbidden();
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/refund", [])->assertForbidden();
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/apply", [])->assertForbidden();
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/withhold", [])->assertForbidden();
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/transactions/1/reverse", [])->assertForbidden();

    $other = Property::create(Access::propertyPayload(['property_name' => 'Other', 'short_code' => 'OTH']));
    Sanctum::actingAs($this->desk);
    $this->getJson("/api/properties/{$other->id}/reservations/{$stay}/security-deposit")->assertForbidden();
    DB::table('reservations')->where('id', $stay)->update(['property_id' => $other->id]);
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit", ['mode' => 'Cash', 'amount' => 1])->assertNotFound();
});

/**
 * A security deposit written the old way: a folio payment of kind "Security Deposit".
 */
function legacyDeposit(int $stayId, float $amount = 5000): int
{
    $folio = stayFolio($stayId);
    $id = DB::table('folio_payments')->insertGetId(['folio_id' => $folio, 'posting_date' => '2026-12-10', 'payment_kind' => 'Security Deposit', 'mode' => 'Cash', 'amount' => $amount, 'created_at' => now(), 'updated_at' => now()]);
    app(Folios::class)->recalculate($folio);

    return $id;
}

it('reports old deposits recorded as payments without changing anything, and keeps counting them as before', function () {
    $live = depositStay();
    $gone = depositStay('Checked Out');
    $liveRow = legacyDeposit($live);
    $goneRow = legacyDeposit($gone, 3000);
    DB::table('folios')->where('reservation_id', $gone)->update(['status' => 'Closed']);

    Artisan::call('folios:reconcile-deposits');
    $output = Artisan::output();

    expect($output)->toContain('1 can be moved, 1 need a person to review')->toContain('Nothing was changed')
        ->and(DB::table('folio_payments')->whereNotNull('reclassified_at')->count())->toBe(0)
        ->and((float) DB::table('folios')->where('reservation_id', $live)->value('balance'))->toBe(-5000.0)
        ->and(DB::table('security_deposit_transactions')->count())->toBe(0);
});

it('moves only the safe old deposits when asked, records it, and does nothing the second time', function () {
    $live = depositStay();
    $gone = depositStay('Checked Out');
    $refunded = depositStay();
    $liveRow = legacyDeposit($live);
    $goneRow = legacyDeposit($gone, 3000);
    legacyDeposit($refunded, 2000);
    DB::table('folio_payments')->insert(['folio_id' => stayFolio($refunded), 'posting_date' => '2026-12-10', 'payment_kind' => 'Refund', 'mode' => 'Cash', 'amount' => -500, 'created_at' => now(), 'updated_at' => now()]);

    Artisan::call('folios:reconcile-deposits', ['--apply' => true]);
    expect(Artisan::output())->toContain('1 deposit(s) moved');

    expect(DB::table('folio_payments')->where('id', $liveRow)->value('reclassified_at'))->not->toBeNull()
        ->and(DB::table('folio_payments')->where('id', $goneRow)->value('reclassified_at'))->toBeNull()
        ->and((float) DB::table('folios')->where('reservation_id', $live)->value('balance'))->toBe(0.0)
        ->and(DB::table('security_deposit_transactions')->where('legacy_folio_payment_id', $liveRow)->value('posting_date'))->toBe('2026-12-10')
        ->and(DB::table('audit_logs')->where('event', 'security_deposit.reconciled')->count())->toBe(1);

    // The original folio row is kept, only marked as moved.
    expect(DB::table('folio_payments')->where('id', $liveRow)->value('amount'))->toEqual(5000);

    Sanctum::actingAs($this->desk);
    $this->getJson("{$this->base}/reservations/{$live}")
        ->assertJsonPath('data.security_deposit.held', 5000)
        ->assertJsonPath('data.security_deposit.legacy_unreconciled', 0);

    Artisan::call('folios:reconcile-deposits', ['--apply' => true]);
    expect(Artisan::output())->toContain('0 deposit(s) moved')
        ->and(DB::table('security_deposit_transactions')->count())->toBe(1);
});
