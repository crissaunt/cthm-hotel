<?php

use App\Models\AuditLog;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    Sanctum::actingAs($this->admin);
});

it('lists audit entries for users with audit.view', function () {
    $this->getJson('/api/audit-logs')->assertOk()->assertJsonStructure(['data', 'links', 'meta']);
});

it('refuses users without audit.view', function () {
    Sanctum::actingAs(Access::userWith(['users.view']));

    $this->getJson('/api/audit-logs')->assertForbidden();
});

it('filters by event', function () {
    $this->postJson('/api/users', [
        'name' => 'Staff',
        'email' => 'staff@example.com',
        'password' => 'temp-pass-123',
        'password_confirmation' => 'temp-pass-123',
    ])->assertCreated();

    $this->getJson('/api/audit-logs?event=user.created')
        ->assertOk()
        ->assertJsonPath('data.0.event', 'user.created');
});

it('is append-only: entries cannot be updated or deleted', function () {
    $log = AuditLog::query()->first() ?? AuditLog::create(['event' => 'test.entry', 'created_at' => now()]);

    expect(fn () => $log->update(['event' => 'changed']))->toThrow(LogicException::class);
    expect(fn () => $log->delete())->toThrow(LogicException::class);
});

it('never stores passwords or tokens', function () {
    $this->postJson('/api/users', [
        'name' => 'Staff',
        'email' => 'staff@example.com',
        'password' => 'temp-pass-123',
        'password_confirmation' => 'temp-pass-123',
    ])->assertCreated();

    $log = AuditLog::query()->where('event', 'user.created')->firstOrFail();

    expect(json_encode($log->changes))->not->toContain('temp-pass-123')
        ->and(json_encode($log->changes))->toContain('[redacted]');
});

it('records logins, and failed logins without the password', function () {
    $user = User::factory()->create(['email' => 'login@example.com']);

    $this->postJson('/api/auth/login', ['email' => 'login@example.com', 'password' => 'password'])->assertCreated();
    $this->postJson('/api/auth/login', ['email' => 'login@example.com', 'password' => 'wrong-secret-99'])->assertUnprocessable();

    expect(AuditLog::query()->where('event', 'auth.login')->where('user_id', $user->id)->exists())->toBeTrue();

    $failed = AuditLog::query()->where('event', 'auth.login_failed')->firstOrFail();

    expect($failed->changes)->toBe(['email' => 'login@example.com'])
        ->and(json_encode($failed->changes))->not->toContain('wrong-secret-99');
});
