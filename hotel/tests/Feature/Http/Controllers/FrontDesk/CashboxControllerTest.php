<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Models\User;
use App\Support\Folio\Folios;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;
use Tests\Support\Finance;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);
    $this->desk = cbUser(['front_desk.view', 'folio.post', 'folio.refund', 'folio.adjust', 'deposits.collect', 'deposits.settle']);
    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    Finance::taxCodes($this->hotel->id);
    $this->base = "/api/properties/{$this->hotel->id}";
    Sanctum::actingAs($this->desk);
});

function cbUser(array $permissions): User
{
    $user = Access::userWith($permissions);
    $user->properties()->attach(test()->hotel);

    return $user;
}

/**
 * A guest in house with an open folio.
 *
 * @return array{0: int, 1: int} The reservation id and the folio id.
 */
function cbStay(): array
{
    $guest = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Leo', 'full_name' => 'Leo Cruz', 'created_at' => now(), 'updated_at' => now()]);
    $stay = DB::table('reservations')->insertGetId([
        'code' => 'RES-'.str()->random(8), 'property_id' => test()->hotel->id, 'guest_id' => $guest, 'guest_name' => 'Leo Cruz', 'status' => 'Checked In',
        'room_type_id' => test()->type->id, 'check_in_date' => '2026-12-11', 'check_out_date' => '2026-12-12', 'nights' => 1, 'adults' => 1,
        'amount_before_tax' => 2500, 'tax_amount' => 300, 'amount_after_tax' => 2800, 'advance_paid' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(Folios::class)->openMissing(test()->hotel, [$stay]);

    return [$stay, (int) DB::table('folios')->where('reservation_id', $stay)->value('id')];
}

function cbOpen(float $cash = 1000): int
{
    return test()->postJson(test()->base.'/cashbox/open', ['opening_cash' => $cash])->assertCreated()->json('data.open.id');
}

it('starts closed, opens with the counted cash and cannot be opened twice', function () {
    $this->getJson("{$this->base}/cashbox")->assertOk()->assertJsonPath('data.open', null)->assertJsonPath('data.closed', []);

    $this->postJson("{$this->base}/cashbox/open", ['opening_cash' => 1500.5])->assertCreated()
        ->assertJsonPath('data.open.opening_cash', 1500.5)->assertJsonPath('data.open.expected', 1500.5)->assertJsonPath('data.open.opened_by', $this->desk->name);

    $this->postJson("{$this->base}/cashbox/open", ['opening_cash' => 10])->assertUnprocessable()->assertJsonValidationErrors('opening_cash');
    expect(DB::table('cashier_sessions')->count())->toBe(1);
    $this->assertDatabaseHas('audit_logs', ['event' => 'cashbox.opened', 'property_id' => $this->hotel->id]);
});

it('refuses a starting count that is not an amount', function (mixed $cash) {
    $this->postJson("{$this->base}/cashbox/open", ['opening_cash' => $cash])->assertUnprocessable()->assertJsonValidationErrors('opening_cash');
})->with(['missing' => [null], 'negative' => [-1], 'fraction of a centavo' => [1.005]]);

it('counts cash payments and leaves other payments out', function () {
    [, $folio] = cbStay();
    cbOpen();

    $this->postJson("{$this->base}/folios/{$folio}/payments", ['mode' => 'Cash', 'amount' => 500])->assertCreated();
    $this->postJson("{$this->base}/folios/{$folio}/payments", ['mode' => 'Card', 'amount' => 700, 'reference' => 'A1'])->assertCreated();

    $this->getJson("{$this->base}/cashbox")
        ->assertJsonPath('data.open.cash_in', 500)->assertJsonPath('data.open.expected', 1500)
        ->assertJsonCount(1, 'data.open.entries')
        ->assertJsonPath('data.open.entries.0.what', 'Payment')->assertJsonPath('data.open.entries.0.guest', 'Leo Cruz')->assertJsonPath('data.open.entries.0.by', $this->desk->name);
});

it('counts a repeated payment request once', function () {
    [, $folio] = cbStay();
    cbOpen();

    foreach (range(1, 2) as $attempt) {
        $this->postJson("{$this->base}/folios/{$folio}/payments", ['mode' => 'Cash', 'amount' => 500, 'idempotency_key' => 'k1'])->assertCreated();
    }

    $this->getJson("{$this->base}/cashbox")->assertJsonPath('data.open.expected', 1500);
});

it('takes refunds and undone payments out again', function () {
    [, $folio] = cbStay();
    cbOpen();
    $this->postJson("{$this->base}/folios/{$folio}/payments", ['mode' => 'Cash', 'amount' => 500])->assertCreated();
    $this->postJson("{$this->base}/folios/{$folio}/payments", ['mode' => 'Cash', 'amount' => 300])->assertCreated();

    $this->postJson("{$this->base}/folios/{$folio}/refunds", ['mode' => 'Cash', 'amount' => 200, 'reason' => 'Overpaid', 'money_returned' => true])->assertCreated();
    $undone = DB::table('folio_payments')->where('amount', 300)->value('id');
    $this->postJson("{$this->base}/folios/{$folio}/payments/{$undone}/reverse", ['reason' => 'Wrong guest'])->assertCreated();

    $this->getJson("{$this->base}/cashbox")
        ->assertJsonPath('data.open.cash_in', 800)->assertJsonPath('data.open.cash_out', 500)->assertJsonPath('data.open.expected', 1300);
});

it('counts a cash deposit in and its return out, but not a deposit put toward the bill', function () {
    [$stay, $folio] = cbStay();
    cbOpen();
    $deposit = "{$this->base}/reservations/{$stay}/security-deposit";
    $this->postJson("{$this->base}/folios/{$folio}/charges", ['charge_type' => 'Minibar', 'description' => 'Water', 'amount' => 1000])->assertCreated();

    $this->postJson($deposit, ['mode' => 'Cash', 'amount' => 5000])->assertCreated();
    $this->getJson("{$this->base}/cashbox")->assertJsonPath('data.open.expected', 6000)->assertJsonPath('data.open.entries.0.what', 'Security deposit');

    $this->postJson("{$deposit}/apply", ['amount' => 1000])->assertCreated();
    $this->getJson("{$this->base}/cashbox")->assertJsonPath('data.open.expected', 6000);

    $this->postJson("{$deposit}/refund", ['amount' => 4000, 'mode' => 'Cash', 'money_returned' => true])->assertCreated();
    $this->getJson("{$this->base}/cashbox")->assertJsonPath('data.open.expected', 2000);
});

it('takes a cash deposit entered in error out again when it is undone', function () {
    [$stay] = cbStay();
    cbOpen();
    $deposit = "{$this->base}/reservations/{$stay}/security-deposit";
    $entry = $this->postJson($deposit, ['mode' => 'Cash', 'amount' => 5000])->assertCreated()->json('data.transaction_id');

    $this->postJson("{$deposit}/transactions/{$entry}/reverse", ['reason' => 'Entered twice'])->assertCreated();

    $this->getJson("{$this->base}/cashbox")->assertJsonPath('data.open.expected', 1000);
});

it('still takes cash while the cashbox is closed, without listing it', function () {
    [, $folio] = cbStay();

    $this->postJson("{$this->base}/folios/{$folio}/payments", ['mode' => 'Cash', 'amount' => 500])->assertCreated();

    expect(DB::table('cashier_transactions')->count())->toBe(0);
});

it('closes when the count matches and lists the shift', function () {
    $id = cbOpen();

    $this->postJson("{$this->base}/cashbox/close", ['session_id' => $id, 'expected_cash' => 1000, 'counted_cash' => 1000])->assertOk()
        ->assertJsonPath('data.open', null)->assertJsonPath('data.closed.0.difference', 0)->assertJsonPath('data.closed.0.closed_by', $this->desk->name);

    $this->postJson("{$this->base}/cashbox/close", ['session_id' => $id, 'expected_cash' => 1000, 'counted_cash' => 1000])->assertUnprocessable()->assertJsonValidationErrors('counted_cash');
    cbOpen(1000);
});

it('needs a reason when the count is short or over', function (float $counted, float $difference) {
    $close = ['session_id' => cbOpen(), 'expected_cash' => 1000, 'counted_cash' => $counted];

    $this->postJson("{$this->base}/cashbox/close", $close)->assertUnprocessable()->assertJsonValidationErrors('note');
    expect(DB::table('cashier_sessions')->value('status'))->toBe('Open');

    $response = $this->postJson("{$this->base}/cashbox/close", $close + ['note' => 'Wrong change given'])->assertOk()->assertJsonPath('data.closed.0.note', 'Wrong change given');
    expect((float) $response->json('data.closed.0.difference'))->toBe($difference);
})->with(['short' => [950.25, -49.75], 'over' => [1020, 20.0]]);

it('refuses to close on a total that changed while staff were counting', function () {
    [, $folio] = cbStay();
    $id = cbOpen();
    $this->postJson("{$this->base}/folios/{$folio}/payments", ['mode' => 'Cash', 'amount' => 500])->assertCreated();

    $this->postJson("{$this->base}/cashbox/close", ['session_id' => $id, 'expected_cash' => 1000, 'counted_cash' => 1000])->assertUnprocessable()->assertJsonValidationErrors('counted_cash');

    expect(DB::table('cashier_sessions')->value('status'))->toBe('Open');
});

it('lets staff without folio.post look but not open or close', function () {
    $id = cbOpen();
    Sanctum::actingAs(cbUser(['front_desk.view']));

    $this->getJson("{$this->base}/cashbox")->assertOk();
    $this->postJson("{$this->base}/cashbox/open", ['opening_cash' => 1])->assertForbidden();
    $this->postJson("{$this->base}/cashbox/close", ['session_id' => $id, 'expected_cash' => 1000, 'counted_cash' => 1000])->assertForbidden();
});

it('keeps each hotel\'s cashbox apart', function () {
    $id = cbOpen();
    $other = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));

    $this->getJson("/api/properties/{$other->id}/cashbox")->assertForbidden();

    $this->desk->properties()->attach($other);
    $this->getJson("/api/properties/{$other->id}/cashbox")->assertOk()->assertJsonPath('data.open', null);
    $this->postJson("/api/properties/{$other->id}/cashbox/close", ['session_id' => $id, 'expected_cash' => 1000, 'counted_cash' => 1000])->assertUnprocessable();
    expect(DB::table('cashier_sessions')->where('id', $id)->value('status'))->toBe('Open');
});

it('warns at End of Day while the cashbox is open, without blocking the close', function () {
    Sanctum::actingAs(cbUser(['front_desk.view', 'folio.post', 'night_audit.close']));
    $check = fn (): array => collect($this->getJson("{$this->base}/night-audit/checks")->assertOk()->json('data.checks'))->firstWhere('key', 'cashier_tills');

    expect($check()['severity'])->toBe('passed');
    cbOpen();
    expect($check()['severity'])->toBe('warning');

    $this->postJson("{$this->base}/night-audit/close", ['business_date' => '2026-12-11'])->assertOk();
});

it('records an advance taken at check-in on a booking with no bill yet, and counts it in the cashbox', function () {
    [$stay, $folio] = cbStay();
    DB::table('folios')->where('id', $folio)->delete();
    DB::table('reservations')->where('id', $stay)->update(['status' => 'Confirmed']);
    cbOpen();

    foreach (range(1, 2) as $attempt) {
        $this->postJson("{$this->base}/reservations/{$stay}/advance", ['mode' => 'Cash', 'amount' => 800, 'idempotency_key' => 'adv-1'])->assertCreated();
    }

    $this->getJson("{$this->base}/reservations/{$stay}")
        ->assertJsonPath('data.payment.advance', 800)->assertJsonPath('data.folio.balance', -800)
        ->assertJsonPath('data.payer.expected.guest', 2000)->assertJsonPath('data.security_deposit.held', 0);
    $this->getJson("{$this->base}/cashbox")->assertJsonPath('data.open.expected', 1800)->assertJsonPath('data.open.entries.0.what', 'Advance payment');
});

it('refuses an advance without a needed reference, for a closed stay, or without folio.post', function () {
    [$stay] = cbStay();
    $url = "{$this->base}/reservations/{$stay}/advance";

    $this->postJson($url, ['mode' => 'GCash', 'amount' => 800])->assertUnprocessable()->assertJsonValidationErrors(['reference' => 'Enter the reference number for this payment.']);

    DB::table('reservations')->where('id', $stay)->update(['status' => 'Checked Out']);
    $this->postJson($url, ['mode' => 'Cash', 'amount' => 800])->assertUnprocessable()->assertJsonValidationErrors('status');

    Sanctum::actingAs(cbUser(['front_desk.view', 'deposits.collect']));
    $this->postJson($url, ['mode' => 'Cash', 'amount' => 800])->assertForbidden();
    expect(DB::table('folio_payments')->count())->toBe(0);
});
