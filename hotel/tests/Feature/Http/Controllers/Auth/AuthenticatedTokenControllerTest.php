<?php

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

describe('login', function () {
    it('returns 201 with a token and the user for valid credentials', function () {
        $user = User::factory()->create(['email' => 'desk@example.com']);

        $response = $this->postJson('/api/auth/login', [
            'email' => 'desk@example.com',
            'password' => 'password',
            'device_name' => 'Front desk PC',
        ]);

        $response->assertCreated()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.email', 'desk@example.com')
            ->assertJsonMissingPath('user.password');
        expect($response->json('token'))->toBeString()->not->toBeEmpty();
        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $user->id,
            'tokenable_type' => User::class,
            'name' => 'Front desk PC',
        ]);
    });

    it('names the token "api" when no device name is sent', function () {
        $user = User::factory()->create();

        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertCreated();

        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $user->id,
            'name' => 'api',
        ]);
    });

    it('issues a token that authenticates later requests', function () {
        $user = User::factory()->create();

        $token = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->json('token');

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);
    });

    it('returns 422 and issues no token for a wrong password', function () {
        $user = User::factory()->create();

        $response = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => 'These credentials do not match our records.']);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    });

    it('returns 422 with the same message for an unknown email', function () {
        $response = $this->postJson('/api/auth/login', [
            'email' => 'nobody@example.com',
            'password' => 'password',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => 'These credentials do not match our records.']);
    });

    it('returns 422 when email and password are missing', function () {
        $response = $this->postJson('/api/auth/login', []);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors([
                'email' => 'The email field is required.',
                'password' => 'The password field is required.',
            ]);
    });

    it('returns 422 when the email is not a valid address', function () {
        $response = $this->postJson('/api/auth/login', [
            'email' => 'not-an-email',
            'password' => 'password',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => 'The email field must be a valid email address.']);
    });

    it('locks login after 5 failed attempts, even with the right password', function () {
        $user = User::factory()->create();

        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'wrong-password',
            ])->assertUnprocessable();
        }

        $response = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertUnprocessable();
        expect($response->json('errors.email.0'))->toStartWith('Too many login attempts.');
        $this->assertDatabaseCount('personal_access_tokens', 0);
    });
});

describe('logout', function () {
    it('returns 204 and revokes the token used for the request', function () {
        $user = User::factory()->create();
        $plainToken = $user->createToken('api')->plainTextToken;

        $this->withToken($plainToken)
            ->postJson('/api/auth/logout')
            ->assertNoContent();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    });

    it('stops the revoked token from authenticating', function () {
        $user = User::factory()->create();
        $plainToken = $user->createToken('api')->plainTextToken;

        $this->withToken($plainToken)->postJson('/api/auth/logout')->assertNoContent();
        $this->app['auth']->forgetGuards();

        $this->withToken($plainToken)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    });

    it('keeps the user\'s other tokens', function () {
        $user = User::factory()->create();
        $phoneToken = $user->createToken('phone')->plainTextToken;
        $user->createToken('desk');

        $this->withToken($phoneToken)->postJson('/api/auth/logout')->assertNoContent();

        expect(PersonalAccessToken::query()->pluck('name')->all())->toBe(['desk']);
    });

    it('returns 401 without a token', function () {
        $this->postJson('/api/auth/logout')->assertUnauthorized();
    });

    it('returns 204 for a user authenticated without a stored token', function () {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/auth/logout')->assertNoContent();
    });
});
