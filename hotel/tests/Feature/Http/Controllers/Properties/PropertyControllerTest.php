<?php

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\User;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    Sanctum::actingAs(User::factory()->admin()->create());
});

it('registers a property and seeds its business date to today in its timezone', function () {
    $this->postJson('/api/properties', Access::propertyPayload())
        ->assertCreated()
        ->assertJsonPath('data.property_name', 'Cebu Harbour Hotel')
        ->assertJsonPath('data.business_date', CarbonImmutable::now('Asia/Manila')->toDateString());

    expect(AuditLog::query()->where('event', 'property.created')->exists())->toBeTrue();
});

it('requires country and timezone rather than falling back to defaults', function () {
    $payload = Access::propertyPayload();
    unset($payload['country']);

    $this->postJson('/api/properties', $payload)->assertUnprocessable()->assertJsonValidationErrors('country');
    $this->postJson('/api/properties', Access::propertyPayload(['timezone' => 'Mars/Olympus']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('timezone');
});

it('rejects a duplicate property name and an unknown property kind', function () {
    Property::create(Access::propertyPayload());

    $this->postJson('/api/properties', Access::propertyPayload(['short_code' => 'OTH']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('property_name');
    $this->postJson('/api/properties', Access::propertyPayload([
        'property_name' => 'Other', 'short_code' => 'OTH', 'property_kind' => 'Castle',
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('property_kind');
});

it('lists only assigned properties to users without properties.access_all', function () {
    $a = Property::create(Access::propertyPayload(['property_name' => 'Hotel A', 'short_code' => 'HA']));
    Property::create(Access::propertyPayload(['property_name' => 'Hotel B', 'short_code' => 'HB']));

    $user = Access::userWith(['properties.view']);
    $user->properties()->attach($a);
    Sanctum::actingAs($user);

    $this->getJson('/api/properties')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.property_name', 'Hotel A');
});

it('lists every property with properties.access_all', function () {
    Property::create(Access::propertyPayload(['property_name' => 'Hotel A', 'short_code' => 'HA']));
    Property::create(Access::propertyPayload(['property_name' => 'Hotel B', 'short_code' => 'HB']));

    Sanctum::actingAs(Access::userWith(['properties.view', 'properties.access_all']));

    $this->getJson('/api/properties')->assertOk()->assertJsonCount(2, 'data');
});

it('refuses an unassigned property with 403', function () {
    $a = Property::create(Access::propertyPayload(['property_name' => 'Hotel A', 'short_code' => 'HA']));
    $b = Property::create(Access::propertyPayload(['property_name' => 'Hotel B', 'short_code' => 'HB']));

    $user = Access::userWith(['properties.view']);
    $user->properties()->attach($a);
    Sanctum::actingAs($user);

    $this->getJson("/api/properties/{$a->id}")->assertOk();
    $this->getJson("/api/properties/{$b->id}")->assertForbidden();
});

it('updates part of a property and keeps its own short code', function () {
    $property = Property::create(Access::propertyPayload());

    $this->patchJson("/api/properties/{$property->id}", [
        'checkin_time' => '15:00',
        'short_code' => 'CHH',
    ])->assertOk()->assertJsonPath('data.checkin_time', '15:00');
});

it('needs properties.manage to register a property', function () {
    Sanctum::actingAs(Access::userWith(['properties.view']));

    $this->postJson('/api/properties', Access::propertyPayload())->assertForbidden();
});
