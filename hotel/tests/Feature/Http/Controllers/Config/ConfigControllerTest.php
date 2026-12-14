<?php

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Property;
use App\Models\Role;
use App\Models\User;
use App\Support\Config\ConfigRegistry;
use Database\Seeders\RbacSeeder;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->property = Property::create(Access::propertyPayload());
    $this->other = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));
    $this->url = fn (string $resource, ?Property $property = null) => '/api/properties/'.($property ?? $this->property)->id.'/config/'.$resource;
});

function configAdmin(): User
{
    return User::factory()->admin()->create();
}

it('lists every configuration type with its fields', function () {
    Sanctum::actingAs(configAdmin());

    $this->getJson('/api/config/resources')
        ->assertOk()
        ->assertJsonCount(count(ConfigRegistry::all()), 'data')
        ->assertJsonPath('data.0.key', 'floors')
        ->assertJsonMissingPath('data.0.fields.0.rules');
});

it('creates a record for the property and audits it', function () {
    Sanctum::actingAs(configAdmin());

    $this->postJson(($this->url)('floors'), ['floor_name' => 'Ground', 'sort_order' => 1])
        ->assertCreated()
        ->assertJsonPath('data.floor_name', 'Ground')
        ->assertJsonPath('data.disabled', false);

    $log = AuditLog::query()->where('event', 'config.created')->firstOrFail();
    expect($log->property_id)->toBe($this->property->id)
        ->and($log->changes['resource'])->toBe('floors');
});

it('only shows records of the requested property', function () {
    Sanctum::actingAs(configAdmin());

    $id = $this->postJson(($this->url)('floors', $this->other), ['floor_name' => 'Rooftop'])->json('data.id');

    $this->getJson(($this->url)('floors'))->assertOk()->assertJsonCount(0, 'data');
    $this->getJson(($this->url)('floors')."/{$id}")->assertNotFound();
    $this->patchJson(($this->url)('floors')."/{$id}", ['floor_name' => 'X'])->assertNotFound();
});

it('validates required fields and codes unique within a property', function () {
    Sanctum::actingAs(configAdmin());

    $this->postJson(($this->url)('market_segments'), [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['code', 'name']);

    $this->postJson(($this->url)('market_segments'), ['code' => 'LEI', 'name' => 'Leisure'])->assertCreated();
    $this->postJson(($this->url)('market_segments'), ['code' => 'LEI', 'name' => 'Leisure 2'])
        ->assertJsonValidationErrors(['code']);
    $this->postJson(($this->url)('market_segments', $this->other), ['code' => 'LEI', 'name' => 'Leisure'])->assertCreated();
});

it('saves the default when an order is left blank', function () {
    Sanctum::actingAs(configAdmin());

    $this->postJson(($this->url)('cancellation_tiers'), ['label' => '7 days', 'days_before' => 7, 'charge_pct' => 50, 'idx' => null])
        ->assertCreated()
        ->assertJsonPath('data.idx', 0);

    $id = $this->postJson(($this->url)('vip_levels'), ['code' => 'GOLD', 'name' => 'Gold', 'sort_order' => null])
        ->assertCreated()
        ->assertJsonPath('data.sort_order', 0)
        ->json('data.id');

    $this->patchJson(($this->url)('vip_levels')."/{$id}", ['sort_order' => null])
        ->assertOk()
        ->assertJsonPath('data.sort_order', 0);
});

it('makes a new room clean and vacant when those are left blank', function () {
    Sanctum::actingAs(configAdmin());

    $type = $this->postJson(($this->url)('room_types'), ['room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500])->json('data.id');

    $this->postJson(($this->url)('rooms'), ['room_number' => '101', 'room_type_id' => $type, 'housekeeping_status' => null])
        ->assertCreated()
        ->assertJsonPath('data.housekeeping_status', 'Clean')
        ->assertJsonPath('data.occupancy_status', 'Vacant');
});

it('refuses a room type from another property when creating a room', function () {
    Sanctum::actingAs(configAdmin());

    $foreign = $this->postJson(($this->url)('room_types', $this->other), [
        'room_type_code' => 'DLX', 'room_type_name' => 'Deluxe', 'base_price' => 3500,
    ])->json('data.id');

    $this->postJson(($this->url)('rooms'), ['room_number' => '101', 'room_type_id' => $foreign])
        ->assertJsonValidationErrors(['room_type_id']);
});

it('saves room type features and returns them as ids', function () {
    Sanctum::actingAs(configAdmin());

    $wifi = $this->postJson(($this->url)('room_features'), ['code' => 'WIFI', 'name' => 'Wi-Fi'])->json('data.id');
    $tv = $this->postJson(($this->url)('room_features'), ['code' => 'TV', 'name' => 'Smart TV'])->json('data.id');

    $type = $this->postJson(($this->url)('room_types'), [
        'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500, 'features' => [$tv, $wifi],
    ])->assertCreated()->json('data');

    expect($type['features'])->toBe(collect([$wifi, $tv])->sort()->values()->all());

    $this->patchJson(($this->url)('room_types')."/{$type['id']}", ['features' => [$wifi]])
        ->assertOk()
        ->assertJsonPath('data.features', [$wifi]);
});

it('numbers seasons and checks their dates', function () {
    Sanctum::actingAs(configAdmin());

    $this->postJson(($this->url)('seasons'), [
        'season_name' => 'Holy Week', 'start_date' => '2027-03-21', 'end_date' => '2027-03-28',
    ])->assertCreated()->assertJsonPath('data.code', 'SEA-00001');

    $this->postJson(($this->url)('seasons'), [
        'season_name' => 'Backwards', 'start_date' => '2027-04-10', 'end_date' => '2027-04-01',
    ])->assertJsonValidationErrors(['end_date']);
});

it('refuses deleting a record that is in use, and deletes one that is not', function () {
    Sanctum::actingAs(configAdmin());

    $type = $this->postJson(($this->url)('room_types'), [
        'room_type_code' => 'STE', 'room_type_name' => 'Suite', 'base_price' => 8000,
    ])->json('data.id');
    $this->postJson(($this->url)('rooms'), ['room_number' => '501', 'room_type_id' => $type])->assertCreated();

    $this->deleteJson(($this->url)('room_types')."/{$type}")->assertUnprocessable();

    $floor = $this->postJson(($this->url)('floors'), ['floor_name' => 'Annex'])->json('data.id');
    $this->deleteJson(($this->url)('floors')."/{$floor}")->assertNoContent();

    expect(AuditLog::query()->where('event', 'config.deleted')->count())->toBe(1);
});

it('audits only the fields that changed', function () {
    Sanctum::actingAs(configAdmin());

    $id = $this->postJson(($this->url)('vip_levels'), ['code' => 'GOLD', 'name' => 'Gold', 'color' => '#D4AF37'])->json('data.id');

    $this->patchJson(($this->url)('vip_levels')."/{$id}", ['name' => 'Gold Member', 'code' => 'GOLD'])->assertOk();

    $log = AuditLog::query()->where('event', 'config.updated')->firstOrFail();
    expect($log->changes['changes'])->toBe(['name' => ['from' => 'Gold', 'to' => 'Gold Member']]);

    $this->patchJson(($this->url)('vip_levels')."/{$id}", ['color' => 'gold'])->assertJsonValidationErrors(['color']);
});

it('lets config.view read but not write', function () {
    $user = Access::userWith(['config.view']);
    $user->properties()->attach($this->property);
    Sanctum::actingAs($user);

    $this->getJson(($this->url)('floors'))->assertOk();
    $this->postJson(($this->url)('floors'), ['floor_name' => 'Ground'])->assertForbidden();
});

it('refuses users without config.view or without access to the property', function () {
    Sanctum::actingAs(Access::userWith(['properties.view', 'properties.access_all']));
    $this->getJson('/api/config/resources')->assertForbidden();

    Sanctum::actingAs(Access::userWith(['config.view', 'config.manage']));
    $this->getJson(($this->url)('floors'))->assertForbidden();
});

it('returns 404 for an unknown configuration type', function () {
    Sanctum::actingAs(configAdmin());

    $this->getJson(($this->url)('spaceships'))->assertNotFound();
});

it('grants new config permissions to existing roles when the seeder runs again', function () {
    (new RbacSeeder)->run();
    $hotelAdmin = Role::where('name', 'Hotel Admin')->firstOrFail();
    $hotelAdmin->permissions()->detach($hotelAdmin->permissions()->whereIn('key', ['config.view', 'config.manage'])->pluck('permissions.id'));
    Permission::whereIn('key', ['config.view', 'config.manage'])->delete();

    (new RbacSeeder)->run();

    expect($hotelAdmin->permissions()->pluck('key')->all())->toContain('config.view', 'config.manage');
});
