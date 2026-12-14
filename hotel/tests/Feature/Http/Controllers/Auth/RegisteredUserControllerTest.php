<?php

use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;

it('returns 201 with a token and creates the user', function () {
    Event::fake([Registered::class]);

    $response = $this->postJson('/api/auth/register', [
        'name' => 'Maria Santos',
        'email' => 'maria@example.com',
        'password' => 'secret-pass-123',
        'password_confirmation' => 'secret-pass-123',
        'device_name' => 'Front desk PC',
    ]);

    $response->assertCreated()
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath('user.name', 'Maria Santos')
        ->assertJsonPath('user.email', 'maria@example.com')
        ->assertJsonMissingPath('user.password');
    expect($response->json('token'))->toBeString()->not->toBeEmpty();
    $user = User::query()->where('email', 'maria@example.com')->sole();
    expect(Hash::check('secret-pass-123', $user->password))->toBeTrue();
    $this->assertDatabaseHas('personal_access_tokens', [
        'tokenable_id' => $user->id,
        'name' => 'Front desk PC',
    ]);
    Event::assertDispatched(Registered::class, fn (Registered $event) => $event->user->is($user));
});

it('issues a token that authenticates later requests', function () {
    $token = $this->postJson('/api/auth/register', [
        'name' => 'Maria Santos',
        'email' => 'maria@example.com',
        'password' => 'secret-pass-123',
        'password_confirmation' => 'secret-pass-123',
    ])->json('token');

    $this->withToken($token)
        ->getJson('/api/auth/me')
        ->assertOk()
        ->assertJsonPath('data.email', 'maria@example.com');
});

it('stores the email in lower case and lets the user log in with any case', function () {
    $this->postJson('/api/auth/register', [
        'name' => 'Maria Santos',
        'email' => 'Maria@Example.com',
        'password' => 'secret-pass-123',
        'password_confirmation' => 'secret-pass-123',
    ])->assertCreated();

    $this->assertDatabaseHas('users', ['email' => 'maria@example.com']);
    $this->postJson('/api/auth/login', [
        'email' => 'MARIA@example.com',
        'password' => 'secret-pass-123',
    ])->assertCreated();
});

it('returns 422 when the email is already registered, in any case', function () {
    User::factory()->create(['email' => 'maria@example.com']);

    $response = $this->postJson('/api/auth/register', [
        'name' => 'Another Maria',
        'email' => 'MARIA@example.com',
        'password' => 'secret-pass-123',
        'password_confirmation' => 'secret-pass-123',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['email' => 'The email has already been taken.']);
    $this->assertDatabaseCount('users', 1);
});

it('returns 422 when the required fields are missing', function () {
    $response = $this->postJson('/api/auth/register', []);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors([
            'name' => 'The name field is required.',
            'email' => 'The email field is required.',
            'password' => 'The password field is required.',
        ]);
});

it('returns 422 when the password confirmation does not match', function () {
    $response = $this->postJson('/api/auth/register', [
        'name' => 'Maria Santos',
        'email' => 'maria@example.com',
        'password' => 'secret-pass-123',
        'password_confirmation' => 'something-else',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['password' => 'The password field confirmation does not match.']);
    $this->assertDatabaseCount('users', 0);
});

it('returns 422 when the password is shorter than 8 characters', function () {
    $response = $this->postJson('/api/auth/register', [
        'name' => 'Maria Santos',
        'email' => 'maria@example.com',
        'password' => 'short',
        'password_confirmation' => 'short',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['password' => 'The password field must be at least 8 characters.']);
});

it('returns 422 when the email is not a valid address', function () {
    $response = $this->postJson('/api/auth/register', [
        'name' => 'Maria Santos',
        'email' => 'not-an-email',
        'password' => 'secret-pass-123',
        'password_confirmation' => 'secret-pass-123',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['email' => 'The email field must be a valid email address.']);
});

it('returns 429 after 10 registration attempts in a minute', function () {
    foreach (range(1, 10) as $attempt) {
        $this->postJson('/api/auth/register', [])->assertUnprocessable();
    }

    $this->postJson('/api/auth/register', [])->assertTooManyRequests();
});
