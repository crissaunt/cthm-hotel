<?php

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\Role;
use App\Models\RoleProfile;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    Sanctum::actingAs($this->admin);
});

it('replaces a user\'s roles and audits the change', function () {
    $target = User::factory()->create();
    $frontDesk = Role::where('name', 'Front Desk')->value('id');

    $this->putJson("/api/users/{$target->id}/roles", ['role_ids' => [$frontDesk]])
        ->assertOk()
        ->assertJsonPath('data.roles.0', 'Front Desk');

    expect($target->fresh()->roles->pluck('name')->all())->toBe(['Front Desk']);
    expect(AuditLog::query()->where('event', 'user.roles_changed')->where('subject_id', $target->id)->exists())->toBeTrue();
});

it('refuses to change your own roles', function () {
    $this->putJson("/api/users/{$this->admin->id}/roles", ['role_ids' => []])->assertUnprocessable();

    expect($this->admin->fresh()->roles->pluck('name')->all())->toContain('Administrator');
});

it('needs users.assign_roles to change roles', function () {
    Sanctum::actingAs(Access::userWith(['users.manage']));
    $target = User::factory()->create();

    $this->putJson("/api/users/{$target->id}/roles", ['role_ids' => []])->assertForbidden();
});

it('applies a role profile by making the user\'s roles exactly the profile\'s roles', function () {
    $target = User::factory()->create();
    $target->roles()->attach(Role::where('name', 'Finance')->value('id'));
    $receptionist = RoleProfile::where('name', 'Receptionist')->value('id');

    $this->postJson("/api/users/{$target->id}/role-profile", ['role_profile_id' => $receptionist])
        ->assertOk();

    expect($target->fresh()->roles->pluck('name')->all())->toBe(['Front Desk']);
});

it('sets which properties a user can work in', function () {
    $target = User::factory()->create();
    $a = Property::create(Access::propertyPayload(['property_name' => 'Hotel A', 'short_code' => 'HA']));
    Property::create(Access::propertyPayload(['property_name' => 'Hotel B', 'short_code' => 'HB']));

    $this->putJson("/api/users/{$target->id}/properties", ['property_ids' => [$a->id]])->assertOk();

    expect($target->fresh()->properties->pluck('id')->all())->toBe([$a->id]);
});
