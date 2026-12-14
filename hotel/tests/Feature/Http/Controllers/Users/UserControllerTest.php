<?php

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
});

function userPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Front Desk 1',
        'email' => 'desk1@example.com',
        'password' => 'temp-pass-123',
        'password_confirmation' => 'temp-pass-123',
    ], $overrides);
}

it('returns 401 to guests', function () {
    $this->getJson('/api/users')->assertUnauthorized();
});

it('returns 403 to users without the permission', function () {
    Sanctum::actingAs(Access::userWith([]));

    $this->getJson('/api/users')->assertForbidden();
    $this->postJson('/api/users', userPayload())->assertForbidden();
});

it('lets a view-only user list but not create', function () {
    Sanctum::actingAs(Access::userWith(['users.view']));

    $this->getJson('/api/users')->assertOk();
    $this->postJson('/api/users', userPayload())->assertForbidden();
});

it('returns 403 to deactivated users even when their role has the permission', function () {
    Sanctum::actingAs(Access::userWith(['users.view', 'users.manage'], active: false));

    $this->getJson('/api/users')->assertForbidden();
});

it('lists users and filters them by search', function () {
    User::factory()->create(['name' => 'Zeferina Santos', 'email' => 'maria@example.com']);
    User::factory()->create(['name' => 'Juan Cruz', 'email' => 'juan@example.com']);
    Sanctum::actingAs($this->admin);

    $this->getJson('/api/users?search=zeferina')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.email', 'maria@example.com');
});

it('creates a staff account with a hashed password and lower-cased email', function () {
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/users', userPayload(['email' => 'Desk1@Example.com']))
        ->assertCreated()
        ->assertJsonPath('data.email', 'desk1@example.com')
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.roles', [])
        ->assertJsonMissingPath('data.password');

    expect(Hash::check('temp-pass-123', User::where('email', 'desk1@example.com')->value('password')))->toBeTrue();
});

it('rejects a duplicate email', function () {
    User::factory()->create(['email' => 'taken@example.com']);
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/users', userPayload(['email' => 'taken@example.com']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');
});

it('requires a confirmed password when creating', function () {
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/users', userPayload(['password_confirmation' => 'different']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('password');
});

it('shows a user and returns 404 for an unknown id', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($this->admin);

    $this->getJson("/api/users/{$user->id}")->assertOk()->assertJsonPath('data.id', $user->id);
    $this->getJson('/api/users/999999')->assertNotFound();
});

it('updates name and keeps the same email without a uniqueness error', function () {
    $user = User::factory()->create(['email' => 'staff@example.com']);
    Sanctum::actingAs($this->admin);

    $this->patchJson("/api/users/{$user->id}", ['name' => 'New Name', 'email' => 'staff@example.com'])
        ->assertOk()
        ->assertJsonPath('data.name', 'New Name');
});

it('stops an actor from deactivating their own account', function () {
    Sanctum::actingAs($this->admin);

    $this->patchJson("/api/users/{$this->admin->id}", ['is_active' => false])->assertUnprocessable();

    expect($this->admin->fresh()->is_active)->toBeTrue();
});

it('deactivates a user, signs them out everywhere and blocks login', function () {
    $user = User::factory()->create();
    $user->createToken('phone');
    Sanctum::actingAs($this->admin);

    $this->patchJson("/api/users/{$user->id}", ['is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    expect($user->fresh()->tokens()->count())->toBe(0);

    $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');
});

it('reactivates a user so they can log in again', function () {
    $user = User::factory()->create(['is_active' => false]);
    Sanctum::actingAs($this->admin);

    $this->patchJson("/api/users/{$user->id}", ['is_active' => true])->assertOk();

    $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertCreated();
});

it('resets a password and signs the user out everywhere', function () {
    $user = User::factory()->create();
    $user->createToken('phone');
    Sanctum::actingAs($this->admin);

    $this->postJson("/api/users/{$user->id}/password", [
        'password' => 'new-pass-456',
        'password_confirmation' => 'new-pass-456',
    ])->assertOk();

    expect($user->fresh()->tokens()->count())->toBe(0);

    $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'new-pass-456'])->assertCreated();
});

it('requires a confirmed password when resetting', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($this->admin);

    $this->postJson("/api/users/{$user->id}/password", [
        'password' => 'new-pass-456',
        'password_confirmation' => 'other',
    ])->assertUnprocessable()->assertJsonValidationErrors('password');
});

it('records account creation in the audit log', function () {
    Sanctum::actingAs($this->admin);

    $id = $this->postJson('/api/users', userPayload())->json('data.id');

    expect(AuditLog::query()->where('event', 'user.created')->where('subject_id', $id)->exists())->toBeTrue();
});
