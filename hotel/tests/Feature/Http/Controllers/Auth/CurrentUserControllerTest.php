<?php

use App\Models\User;
use Laravel\Sanctum\Sanctum;

it('returns the authenticated user', function () {
    $user = User::factory()->create([
        'name' => 'Maria Santos',
        'email' => 'maria@example.com',
    ]);
    Sanctum::actingAs($user);

    $response = $this->getJson('/api/auth/me');

    $response->assertOk()
        ->assertJsonPath('data.id', $user->id)
        ->assertJsonPath('data.name', 'Maria Santos')
        ->assertJsonPath('data.email', 'maria@example.com')
        ->assertJsonMissingPath('data.password')
        ->assertJsonMissingPath('data.remember_token');
});

it('returns 401 without a token', function () {
    $this->getJson('/api/auth/me')->assertUnauthorized();
});

it('returns 401 for an invalid token', function () {
    $this->withToken('1|not-a-real-token')
        ->getJson('/api/auth/me')
        ->assertUnauthorized();
});

it('returns 401 as JSON when the client does not ask for JSON', function () {
    $this->get('/api/auth/me')
        ->assertUnauthorized()
        ->assertJsonPath('message', 'Unauthenticated.');
});
