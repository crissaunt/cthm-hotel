<?php

use App\Models\AuditLog;
use App\Models\Property;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());

    $this->manager = Access::userWith(['fb.view']);
    $this->manager->properties()->attach($this->hotel);
    Sanctum::actingAs($this->manager);

    $this->poolsideId = outletRow($this->hotel->id, 'Poolside Bar', 'Bar', 18, 1);
    $this->terraceId = outletRow($this->hotel->id, 'The Terrace Restaurant', 'Restaurant', 5, 2);

    $this->base = "/api/properties/{$this->hotel->id}/fb/outlets";
});

function outletRow(int $propertyId, string $name, string $type, float $taxPercent, int $sortOrder): int
{
    return DB::table('fb_outlets')->insertGetId([
        'property_id' => $propertyId,
        'name' => $name,
        'type' => $type,
        'tax_percent' => $taxPercent,
        'sort_order' => $sortOrder,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('lists the outlets with their type and tax, plus the types to pick from', function () {
    $this->getJson($this->base)
        ->assertOk()
        ->assertJsonPath('data.outlets.0.name', 'Poolside Bar')
        ->assertJsonPath('data.outlets.0.type', 'Bar')
        ->assertJsonPath('data.outlets.0.tax_percent', 18)
        ->assertJsonPath('data.outlets.1.tax_percent', 5)
        ->assertJsonPath('data.types.0', 'Restaurant');
});

it('adds an outlet at the end of the list', function () {
    $this->postJson($this->base, ['name' => 'Coffee Corner', 'type' => 'Cafe', 'tax_percent' => 12])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Coffee Corner')
        ->assertJsonPath('data.type', 'Cafe')
        ->assertJsonPath('data.tax_percent', 12);

    $this->getJson($this->base)->assertJsonPath('data.outlets.2.name', 'Coffee Corner');
    expect(AuditLog::query()->where('event', 'fb.outlet_created')->exists())->toBeTrue();
});

it('rejects an outlet with a name already used in the hotel, an unknown type or a tax above 100', function () {
    $this->postJson($this->base, ['name' => 'Poolside Bar', 'type' => 'Bar', 'tax_percent' => 10])
        ->assertUnprocessable()->assertJsonValidationErrors('name');

    $this->postJson($this->base, ['name' => 'Spa Lounge', 'type' => 'Nightclub', 'tax_percent' => 10])
        ->assertUnprocessable()->assertJsonValidationErrors('type');

    $this->postJson($this->base, ['name' => 'Spa Lounge', 'type' => 'Bar', 'tax_percent' => 101])
        ->assertUnprocessable()->assertJsonValidationErrors('tax_percent');
});

it('changes an outlet and lets it keep its own name', function () {
    $this->patchJson("{$this->base}/{$this->terraceId}", ['name' => 'The Terrace Restaurant', 'tax_percent' => 12])
        ->assertOk()
        ->assertJsonPath('data.tax_percent', 12);

    expect(AuditLog::query()->where('event', 'fb.outlet_updated')->exists())->toBeTrue();
});

it('does not change an outlet from another hotel', function () {
    $otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Davao Inn', 'short_code' => 'DVO']));
    $foreignId = outletRow($otherHotel->id, 'Lobby Cafe', 'Cafe', 10, 1);

    $this->patchJson("{$this->base}/{$foreignId}", ['tax_percent' => 1])->assertNotFound();
});

it('does not let a user without fb.view change an outlet', function () {
    $plainUser = Access::userWith([]);
    $plainUser->properties()->attach($this->hotel);
    Sanctum::actingAs($plainUser);

    $this->patchJson("{$this->base}/{$this->poolsideId}", ['tax_percent' => 1])->assertForbidden();
});
