<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Support\Folio\Folios;
use App\Support\Folio\Ledger;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;
use Tests\Support\Finance;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);
    $this->desk = Access::userWith(['front_desk.view', 'folio.post', 'folio.adjust', 'deposits.collect', 'deposits.settle']);
    $this->desk->properties()->attach($this->hotel);
    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    Finance::taxCodes($this->hotel->id);
    $this->company = DB::table('corporate_accounts')->insertGetId(['company_name' => 'Acme Corp', 'credit_allowed' => true, 'created_at' => now(), 'updated_at' => now()]);
    $this->agent = DB::table('travel_agents')->insertGetId(['agent_name' => 'Sunrise Tours', 'credit_allowed' => true, 'created_at' => now(), 'updated_at' => now()]);
    $this->base = "/api/properties/{$this->hotel->id}";
    Sanctum::actingAs($this->desk);
});

function payerStay(array $overrides = []): int
{
    $hotel = test()->hotel;
    $room = DB::table('rooms')->insertGetId(['property_id' => $hotel->id, 'room_type_id' => test()->type->id, 'room_number' => (string) random_int(100, 99999), 'occupancy_status' => 'Occupied', 'housekeeping_status' => 'Clean', 'created_at' => now(), 'updated_at' => now()]);

    $guest = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Leo', 'full_name' => 'Leo Cruz', 'created_at' => now(), 'updated_at' => now()]);

    return DB::table('reservations')->insertGetId(array_merge([
        'guest_id' => $guest,
        'code' => 'RES-'.str()->random(8), 'property_id' => $hotel->id, 'guest_name' => 'Leo Cruz', 'status' => 'Checked In',
        'room_type_id' => test()->type->id, 'room_id' => $room, 'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-11',
        'nights' => 1, 'adults' => 1, 'amount_before_tax' => 2500, 'tax_amount' => 300, 'amount_after_tax' => 2800, 'advance_paid' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ], $overrides));
}

function payerFolio(int $stay): int
{
    app(Folios::class)->openMissing(test()->hotel, [$stay]);

    return (int) DB::table('folios')->where('reservation_id', $stay)->value('id');
}

function payerRoomNight(int $stay): int
{
    $folio = payerFolio($stay);

    return DB::transaction(fn (): int => app(Ledger::class)->postCharge(test()->hotel, app(Ledger::class)->lockFolio(test()->hotel, $folio), 'Room', 'Room night', 280000, [
        'fixed_tax' => ['rate_micros' => 120000, 'net' => 250000, 'tax' => 30000],
    ]));
}

function payerSet(int $stay, array $body)
{
    return test()->putJson(test()->base."/reservations/{$stay}/payer", $body);
}

it('shows the expected cost before any room night is posted, and suggests the company on the booking', function () {
    $stay = payerStay(['status' => 'Confirmed', 'company_id' => $this->company]);

    $this->getJson("{$this->base}/reservations/{$stay}")
        ->assertJsonPath('data.payer.kind', 'guest')
        ->assertJsonPath('data.payer.suggested.name', 'Acme Corp')
        ->assertJsonPath('data.payer.expected.stay', 2800)
        ->assertJsonPath('data.payer.expected.guest', 2800);

    payerSet($stay, ['kind' => 'company', 'account_id' => $this->company, 'reference' => 'PO-77'])->assertOk()
        ->assertJsonPath('data.kind', 'company')->assertJsonPath('data.name', 'Acme Corp')->assertJsonPath('data.reference', 'PO-77')
        ->assertJsonPath('data.expected.account', 2800)->assertJsonPath('data.expected.guest', 0)->assertJsonPath('data.suggested', null);

    payerSet($stay, ['kind' => 'guest'])->assertOk()->assertJsonPath('data.kind', 'guest')->assertJsonPath('data.suggested', null);
    expect(DB::table('audit_logs')->where('event', 'reservation.payer_changed')->count())->toBe(2);
});

it('bills the room to the company at check-out once the guest has paid the extras', function () {
    $stay = payerStay();
    payerRoomNight($stay);
    $folio = payerFolio($stay);
    $this->postJson("{$this->base}/folios/{$folio}/charges", ['charge_type' => 'Minibar', 'description' => 'Water', 'amount' => 500])->assertCreated();
    payerSet($stay, ['kind' => 'company', 'account_id' => $this->company, 'reference' => 'PO-77'])->assertOk()
        ->assertJsonPath('data.covered', 2800)->assertJsonPath('data.guest_owes', 560);

    $this->postJson("{$this->base}/reservations/{$stay}/check-out")->assertUnprocessable()->assertJsonValidationErrors('balance');
    expect(DB::table('city_ledger_entries')->count())->toBe(0);

    $this->postJson("{$this->base}/folios/{$folio}/payments", ['mode' => 'Cash', 'amount' => 560])->assertCreated();
    $this->postJson("{$this->base}/reservations/{$stay}/check-out")->assertOk();
    $this->postJson("{$this->base}/reservations/{$stay}/check-out")->assertUnprocessable();

    expect(DB::table('city_ledger_entries')->count())->toBe(1)
        ->and((float) DB::table('city_ledger_entries')->value('debit'))->toBe(2800.0)
        ->and((float) DB::table('city_ledger_accounts')->value('balance'))->toBe(2800.0)
        ->and(DB::table('folios')->where('id', $folio)->value('status'))->toBe('Closed');

    $this->getJson("{$this->base}/billing-accounts/company/{$this->company}")->assertOk()
        ->assertJsonPath('data.owed', 2800)->assertJsonPath('data.entries.0.guest', 'Leo Cruz')
        ->assertJsonPath('data.entries.0.reference', 'PO-77')->assertJsonPath('data.entries.0.amount', 2800);
    $this->getJson("{$this->base}/reservations/{$stay}")->assertJsonPath('data.payer.billed', true)->assertJsonPath('data.payer.covered', 2800);
});

it('bills a travel agent, and keeps what the guest paid before as the guest\'s credit', function () {
    $stay = payerStay();
    $charge = payerRoomNight($stay);
    $folio = payerFolio($stay);
    $this->postJson("{$this->base}/folios/{$folio}/payments", ['mode' => 'Cash', 'amount' => 2500, 'payment_kind' => 'Advance'])->assertCreated();
    payerSet($stay, ['kind' => 'travel_agent', 'account_id' => $this->agent])->assertOk()->assertJsonPath('data.guest_owes', -2500);

    $this->postJson("{$this->base}/reservations/{$stay}/check-out")->assertOk();

    $row = DB::table('folios')->where('id', $folio)->first();
    expect((float) $row->balance)->toBe(-2500.0)->and($row->status)->toBe('Open');
    $this->getJson("{$this->base}/billing-accounts/travel_agent/{$this->agent}")->assertJsonPath('data.owed', 2800);

    // The account has been billed, so the bill can no longer change under it.
    $this->postJson("{$this->base}/folios/{$folio}/charges/{$charge}/reverse", ['reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('charge');
    $this->postJson("{$this->base}/folios/{$folio}/charges/{$charge}/adjust", ['reason' => 'x', 'amount' => 10])->assertUnprocessable()->assertJsonValidationErrors('charge');
    $payment = DB::table('folio_payments')->where('payment_kind', 'Billed to Account')->value('id');
    $this->postJson("{$this->base}/folios/{$folio}/payments/{$payment}/reverse", ['reason' => 'x'])->assertUnprocessable();
    payerSet($stay, ['kind' => 'guest'])->assertUnprocessable()->assertJsonValidationErrors('status');
});

it('refuses an account that is off, not approved or missing, and a stay of another hotel', function () {
    $stay = payerStay();
    DB::table('corporate_accounts')->where('id', $this->company)->update(['credit_allowed' => false]);
    DB::table('travel_agents')->where('id', $this->agent)->update(['disabled' => true]);

    payerSet($stay, ['kind' => 'company', 'account_id' => $this->company])->assertUnprocessable()->assertJsonValidationErrors('account_id');
    payerSet($stay, ['kind' => 'travel_agent', 'account_id' => $this->agent])->assertUnprocessable()->assertJsonValidationErrors('account_id');
    payerSet($stay, ['kind' => 'company'])->assertUnprocessable()->assertJsonValidationErrors('account_id');

    $other = Property::create(Access::propertyPayload(['property_name' => 'Other', 'short_code' => 'OTH']));
    payerSet(payerStay(['property_id' => $other->id]), ['kind' => 'guest'])->assertNotFound();

    $viewer = Access::userWith(['front_desk.view']);
    $viewer->properties()->attach($this->hotel);
    Sanctum::actingAs($viewer);
    payerSet($stay, ['kind' => 'guest'])->assertForbidden();
});

it('puts a deposit only toward the guest\'s share, and lists only that share as owed', function () {
    $stay = payerStay();
    payerRoomNight($stay);
    $folio = payerFolio($stay);
    $this->postJson("{$this->base}/folios/{$folio}/charges", ['charge_type' => 'Minibar', 'description' => 'Water', 'amount' => 500])->assertCreated();
    payerSet($stay, ['kind' => 'company', 'account_id' => $this->company])->assertOk();
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit", ['mode' => 'Cash', 'amount' => 3000])->assertCreated();

    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/apply", ['amount' => 561])->assertUnprocessable()->assertJsonValidationErrors('amount');
    $this->getJson("{$this->base}/in-house")->assertJsonFragment(['balance' => 560]);
    $this->postJson("{$this->base}/reservations/{$stay}/security-deposit/apply", ['amount' => 560])->assertCreated();
});

it('bills nothing when a supervisor lets the guest leave with no room night posted', function () {
    $stay = payerStay();
    payerSet($stay, ['kind' => 'company', 'account_id' => $this->company])->assertOk();
    $supervisor = Access::userWith(['front_desk.view', 'folio.waive_room_charge']);
    $supervisor->properties()->attach($this->hotel);
    Sanctum::actingAs($supervisor);

    $this->postJson("{$this->base}/reservations/{$stay}/check-out", ['no_room_charge_reason' => 'Moved to our other hotel'])->assertOk();
    expect(DB::table('city_ledger_entries')->count())->toBe(0);
});
