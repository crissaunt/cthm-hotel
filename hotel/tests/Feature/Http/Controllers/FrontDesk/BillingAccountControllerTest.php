<?php

use App\Models\Property;
use App\Support\Cashbox;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    $this->desk = Access::userWith(['front_desk.view', 'folio.post']);
    $this->desk->properties()->attach($this->hotel);
    $this->base = "/api/properties/{$this->hotel->id}/billing-accounts";
});

it('adds a company and a travel agent, and lists both with nothing owed', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson($this->base, ['kind' => 'company', 'name' => 'Acme Corp', 'contact_email' => 'ap@acme.test', 'can_be_billed' => true])
        ->assertCreated()->assertJsonPath('data.name', 'Acme Corp')->assertJsonPath('data.can_be_billed', true);
    $this->postJson($this->base, ['kind' => 'travel_agent', 'name' => 'Sunrise Tours', 'agent_type' => 'OTA'])
        ->assertCreated()->assertJsonPath('data.agent_type', 'OTA')->assertJsonPath('data.can_be_billed', false);

    $this->getJson($this->base)->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.kind', 'company')->assertJsonPath('data.0.owed', 0)
        ->assertJsonPath('data.1.kind', 'travel_agent')->assertJsonPath('data.1.active', true);

    expect(DB::table('audit_logs')->where('event', 'billing_account.created')->count())->toBe(2);
});

it('edits an account and turns it off', function () {
    $id = DB::table('corporate_accounts')->insertGetId(['company_name' => 'Acme Corp', 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);

    $this->patchJson("{$this->base}/company/{$id}", ['name' => 'Acme Corp', 'contact_name' => 'Ana', 'can_be_billed' => true, 'active' => false])
        ->assertOk()->assertJsonPath('data.contact_name', 'Ana')->assertJsonPath('data.active', false);

    expect((bool) DB::table('corporate_accounts')->where('id', $id)->value('disabled'))->toBeTrue()
        ->and(DB::table('audit_logs')->where('event', 'billing_account.updated')->count())->toBe(1);
});

it('refuses a name already used, an unknown agent type and an unknown account', function () {
    DB::table('corporate_accounts')->insert(['company_name' => 'Acme Corp', 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);

    $this->postJson($this->base, ['kind' => 'company', 'name' => 'Acme Corp'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson($this->base, ['kind' => 'travel_agent', 'name' => 'X', 'agent_type' => 'Nope'])->assertUnprocessable()->assertJsonValidationErrors('agent_type');
    $this->getJson("{$this->base}/company/999")->assertNotFound();
    $this->patchJson("{$this->base}/travel_agent/999", ['name' => 'Z'])->assertNotFound();
});

it('needs the folio permission to change accounts, and access to the hotel', function () {
    $viewer = Access::userWith(['front_desk.view']);
    $viewer->properties()->attach($this->hotel);
    Sanctum::actingAs($viewer);

    $this->getJson($this->base)->assertOk();
    $this->postJson($this->base, ['kind' => 'company', 'name' => 'Acme'])->assertForbidden();

    $other = Property::create(Access::propertyPayload(['property_name' => 'Other', 'short_code' => 'OTH']));
    $this->getJson("/api/properties/{$other->id}/billing-accounts")->assertForbidden();
});

/** A company that owes this hotel the given amount for one stay. */
function baCompanyOwing(float $amount): int
{
    $company = DB::table('corporate_accounts')->insertGetId(['company_name' => 'Acme Corp', 'credit_allowed' => true, 'created_at' => now(), 'updated_at' => now()]);
    $account = DB::table('city_ledger_accounts')->insertGetId(['property_id' => test()->hotel->id, 'company_id' => $company, 'balance' => $amount, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('city_ledger_entries')->insert(['account_id' => $account, 'property_id' => test()->hotel->id, 'posting_date' => '2026-12-11', 'kind' => 'Invoice', 'debit' => $amount, 'credit' => 0, 'created_at' => now(), 'updated_at' => now()]);

    return $company;
}

it('records what an account pays, up to what it owes, once per request', function () {
    $url = "{$this->base}/company/".baCompanyOwing(8000).'/payments';
    Sanctum::actingAs($this->desk);

    $this->postJson($url, ['mode' => 'Cheque', 'amount' => 100])->assertJsonValidationErrors('reference');
    $this->postJson($url, ['mode' => 'Cash', 'amount' => 8000.01])->assertJsonValidationErrors(['amount' => 'This account owes ₱8,000.00.']);

    $body = ['mode' => 'Cheque', 'amount' => 5000, 'reference' => 'CH-1'];
    $this->postJson($url, $body, ['Idempotency-Key' => 'pay-1'])->assertCreated()
        ->assertJsonPath('data.owed', 3000)
        ->assertJsonPath('data.entries.0.kind', 'Payment')
        ->assertJsonPath('data.entries.0.mode', 'Cheque')
        ->assertJsonPath('data.entries.0.amount', -5000);
    $this->postJson($url, $body, ['Idempotency-Key' => 'pay-1'])->assertOk()->assertJsonPath('data.owed', 3000);

    $this->postJson($url, ['mode' => 'Cash', 'amount' => 3000])->assertCreated()->assertJsonPath('data.owed', 0);
    $this->postJson($url, ['mode' => 'Cash', 'amount' => 1])->assertJsonValidationErrors(['amount' => 'This account owes nothing']);

    expect((float) DB::table('city_ledger_accounts')->value('balance'))->toBe(0.0)
        ->and(DB::table('audit_logs')->where('event', 'billing_account.payment_recorded')->count())->toBe(2);
});

it('puts cash from an account in the open cashbox, and takes it out when the payment is undone', function () {
    $url = "{$this->base}/company/".baCompanyOwing(8000).'/payments';
    $manager = Access::userWith(['front_desk.view', 'folio.post', 'folio.adjust']);
    $manager->properties()->attach($this->hotel);
    Sanctum::actingAs($manager);
    app(Cashbox::class)->open($this->hotel, 0, $manager);

    $payment = $this->postJson($url, ['mode' => 'Cash', 'amount' => 2000])->assertCreated()->json('data.entries.0.id');
    expect((float) DB::table('cashier_transactions')->sum('amount'))->toBe(2000.0);

    $this->postJson("{$url}/{$payment}/reverse", [])->assertJsonValidationErrors('reason');
    $this->postJson("{$url}/{$payment}/reverse", ['reason' => 'Wrong company'])->assertOk()
        ->assertJsonPath('data.owed', 8000)
        ->assertJsonPath('data.entries.0.kind', 'Adjustment')
        ->assertJsonPath('data.entries.1.undone', true);
    $this->postJson("{$url}/{$payment}/reverse", ['reason' => 'Again'])->assertJsonValidationErrors('payment');

    expect((float) DB::table('cashier_transactions')->sum('amount'))->toBe(0.0);

    Sanctum::actingAs($this->desk);
    $this->postJson("{$url}/{$payment}/reverse", ['reason' => 'No right'])->assertForbidden();
});

it('refuses a payment to an account of another hotel that owes nothing here', function () {
    $company = baCompanyOwing(8000);
    $other = Property::create(Access::propertyPayload(['property_name' => 'Other', 'short_code' => 'OTH']));
    $this->desk->properties()->attach($other);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$other->id}/billing-accounts/company/{$company}/payments", ['mode' => 'Cash', 'amount' => 100])->assertJsonValidationErrors('amount');
});
