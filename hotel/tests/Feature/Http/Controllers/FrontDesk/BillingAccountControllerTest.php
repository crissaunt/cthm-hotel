<?php

use App\Models\Property;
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
