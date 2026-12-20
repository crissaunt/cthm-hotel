<?php

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\Role;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\Support\Access\RoleDefinitions;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    $this->otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));

    $this->manager = Access::userWith(['staff.view', 'staff.manage', 'properties.view', 'business_date.view', 'audit.view', 'config.view', 'front_desk.view', 'folio.post', 'folio.refund', 'deposits.collect', 'deposits.settle', 'reservations.cancel', 'reservations.amend']);
    $this->manager->properties()->attach($this->hotel);

    $this->staffRole = Role::where('name', 'Front Desk')->firstOrFail();
    $this->password = ['password' => 'Harbour-View-2026', 'password_confirmation' => 'Harbour-View-2026'];
});

function staffIn(Property $property, array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    $user->properties()->attach($property);

    return $user;
}

it('summarises the hotel for the portal dashboard', function () {
    $type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    Room::forceCreate(['property_id' => $this->hotel->id, 'room_number' => '101', 'room_type_id' => $type->id, 'housekeeping_status' => 'Dirty']);
    Room::forceCreate(['property_id' => $this->hotel->id, 'room_number' => '102', 'room_type_id' => $type->id, 'housekeeping_status' => 'Clean']);
    Sanctum::actingAs($this->manager);

    $this->getJson("/api/properties/{$this->hotel->id}/summary")
        ->assertOk()
        ->assertJsonPath('data.property.short_code', 'CHH')
        ->assertJsonPath('data.counts.rooms', 2)
        ->assertJsonPath('data.counts.room_types', 1)
        ->assertJsonPath('data.counts.staff', 1)
        ->assertJsonPath('data.housekeeping.Dirty', 1);
});

it('hides recent activity from users without audit.view', function () {
    $clerk = Access::userWith(['properties.view']);
    $clerk->properties()->attach($this->hotel);
    Sanctum::actingAs($clerk);

    $this->getJson("/api/properties/{$this->hotel->id}/summary")
        ->assertOk()
        ->assertJsonPath('data.recent_activity', null);
});

it('lists only the staff assigned to the hotel', function () {
    staffIn($this->hotel, ['name' => 'Ana Cruz']);
    staffIn($this->otherHotel, ['name' => 'Ben Reyes']);
    Sanctum::actingAs($this->manager);

    $names = collect($this->getJson("/api/properties/{$this->hotel->id}/staff")->assertOk()->json('data'))->pluck('name');

    expect($names->all())->toContain('Ana Cruz')->not->toContain('Ben Reyes');
});

it('creates staff assigned to the hotel with assignable roles, and audits it', function () {
    Sanctum::actingAs($this->manager);

    $this->postJson("/api/properties/{$this->hotel->id}/staff", [
        'name' => 'Carla Diaz', 'email' => 'Carla@Example.com', 'role_ids' => [$this->staffRole->id], ...$this->password,
    ])->assertCreated()->assertJsonPath('data.roles', ['Front Desk']);

    $carla = User::where('email', 'carla@example.com')->firstOrFail();
    expect($carla->properties()->pluck('properties.id')->all())->toBe([$this->hotel->id]);

    $log = AuditLog::where('event', 'staff.created')->firstOrFail();
    expect($log->property_id)->toBe($this->hotel->id)
        ->and($log->changes)->not->toHaveKey('password');
});

it('refuses roles the manager does not fully hold, including Administrator', function () {
    Sanctum::actingAs($this->manager);
    $admin = Role::where('name', RoleDefinitions::SYSTEM_ROLE)->firstOrFail();
    $finance = Role::where('name', 'Finance')->firstOrFail(); // needs business_date.backdate

    $ids = collect($this->getJson("/api/properties/{$this->hotel->id}/assignable-roles")->assertOk()->json('data'))->pluck('id');
    expect($ids->all())->toContain($this->staffRole->id)->not->toContain($admin->id)->not->toContain($finance->id);

    $this->postJson("/api/properties/{$this->hotel->id}/staff", [
        'name' => 'Eve', 'email' => 'eve@example.com', 'role_ids' => [$admin->id], ...$this->password,
    ])->assertJsonValidationErrors(['role_ids.0']);
});

it('keeps roles the manager cannot assign when changing roles', function () {
    $finance = Role::where('name', 'Finance')->firstOrFail();
    $member = staffIn($this->hotel);
    $member->roles()->attach($finance);
    Sanctum::actingAs($this->manager);

    $this->putJson("/api/properties/{$this->hotel->id}/staff/{$member->id}/roles", ['role_ids' => [$this->staffRole->id]])
        ->assertOk();

    expect($member->roles()->pluck('name')->sort()->values()->all())->toBe(['Finance', 'Front Desk']);
});

it('refuses staff of another hotel, system accounts and the manager themselves', function () {
    Sanctum::actingAs($this->manager);

    $elsewhere = staffIn($this->otherHotel);
    $this->patchJson("/api/properties/{$this->hotel->id}/staff/{$elsewhere->id}", ['name' => 'X'])->assertNotFound();

    $systemAdmin = User::factory()->admin()->create();
    $systemAdmin->properties()->attach($this->hotel);
    $this->patchJson("/api/properties/{$this->hotel->id}/staff/{$systemAdmin->id}", ['is_active' => false])->assertForbidden();

    $this->deleteJson("/api/properties/{$this->hotel->id}/staff/{$this->manager->id}")->assertUnprocessable();
});

it('deactivates staff and signs them out everywhere', function () {
    $member = staffIn($this->hotel);
    $member->createToken('web');
    Sanctum::actingAs($this->manager);

    $this->patchJson("/api/properties/{$this->hotel->id}/staff/{$member->id}", ['is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    expect($member->tokens()->count())->toBe(0);
});

it('removes access to the hotel but keeps the account', function () {
    $member = staffIn($this->hotel);
    Sanctum::actingAs($this->manager);

    $this->deleteJson("/api/properties/{$this->hotel->id}/staff/{$member->id}")->assertNoContent();

    expect($member->properties()->count())->toBe(0)
        ->and(User::find($member->id))->not->toBeNull();
});

it('refuses staff management without staff.manage or for an unassigned hotel', function () {
    $viewer = Access::userWith(['staff.view']);
    $viewer->properties()->attach($this->hotel);
    Sanctum::actingAs($viewer);

    $this->getJson("/api/properties/{$this->hotel->id}/staff")->assertOk();
    $this->postJson("/api/properties/{$this->hotel->id}/staff", [])->assertForbidden();

    Sanctum::actingAs($this->manager);
    $this->getJson("/api/properties/{$this->otherHotel->id}/staff")->assertForbidden();
});

it('shows hotel users only audit entries for their hotels', function () {
    AuditLog::create(['event' => 'test.here', 'property_id' => $this->hotel->id, 'created_at' => now()]);
    AuditLog::create(['event' => 'test.there', 'property_id' => $this->otherHotel->id, 'created_at' => now()]);
    AuditLog::create(['event' => 'test.system', 'created_at' => now()]);
    Sanctum::actingAs($this->manager);

    $events = collect($this->getJson('/api/audit-logs')->assertOk()->json('data'))->pluck('event');

    expect($events->all())->toBe(['test.here']);
});

it('gives Hotel Admin hotel-portal permissions rather than system user management', function () {
    $permissions = RoleDefinitions::roles()['Hotel Admin']['permissions'];

    expect($permissions)->toContain('staff.manage', 'config.manage')
        ->not->toContain('users.manage', 'properties.manage');
});

it('gives Hotel Admin the food and beverage portal', function () {
    $permissions = RoleDefinitions::roles()['Hotel Admin']['permissions'];

    expect($permissions)->toContain('fb.view');
});
