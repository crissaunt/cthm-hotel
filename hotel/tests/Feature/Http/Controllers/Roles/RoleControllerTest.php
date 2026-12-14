<?php

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\Access\PermissionCatalogue;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    Sanctum::actingAs($this->admin);
});

it('lists roles with their permissions', function () {
    $this->getJson('/api/roles')
        ->assertOk()
        ->assertJsonFragment(['name' => 'Administrator', 'is_system' => true]);
});

it('lists the permission catalogue', function () {
    $this->getJson('/api/permissions')
        ->assertOk()
        ->assertJsonCount(count(PermissionCatalogue::keys()), 'data');
});

it('creates a custom role with permissions', function () {
    $this->postJson('/api/roles', [
        'name' => 'Ops Lead',
        'permissions' => ['properties.view', 'audit.view'],
    ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Ops Lead')
        ->assertJsonPath('data.permissions', ['audit.view', 'properties.view']);
});

it('rejects permission keys that are not in the catalogue', function () {
    $this->postJson('/api/roles', ['name' => 'Bad', 'permissions' => ['made.up']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('permissions.0');
});

it('protects the Administrator role from edits and deletion', function () {
    $role = Role::where('name', 'Administrator')->firstOrFail();

    $this->patchJson("/api/roles/{$role->id}", ['name' => 'Renamed'])->assertUnprocessable();
    $this->patchJson("/api/roles/{$role->id}", ['permissions' => []])->assertUnprocessable();
    $this->deleteJson("/api/roles/{$role->id}")->assertUnprocessable();

    expect($role->fresh()->name)->toBe('Administrator');
});

it('refuses to delete a role that is still assigned, then allows it once unassigned', function () {
    $role = Role::create(['name' => 'Temporary']);
    $user = User::factory()->create();
    $user->roles()->attach($role);

    $this->deleteJson("/api/roles/{$role->id}")->assertUnprocessable();

    $user->roles()->detach($role);

    $this->deleteJson("/api/roles/{$role->id}")->assertNoContent();
});

it('needs roles.manage to create a role', function () {
    Sanctum::actingAs(Access::userWith(['roles.view']));

    $this->postJson('/api/roles', ['name' => 'Nope'])->assertForbidden();
});

it('applies a permission grant on the very next request', function () {
    $user = Access::userWith(['roles.view']);
    Sanctum::actingAs($user);

    $this->postJson('/api/roles', ['name' => 'First'])->assertForbidden();

    $user->roles()->first()->permissions()->attach(
        Permission::query()->where('key', 'roles.manage')->value('id'),
    );

    $this->postJson('/api/roles', ['name' => 'Second'])->assertCreated();
});
