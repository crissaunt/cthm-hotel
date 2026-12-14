<?php

use App\Models\Role;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Sanctum::actingAs(User::factory()->admin()->create());
});

it('seeds the seven Kamra job positions', function () {
    $response = $this->getJson('/api/role-profiles')->assertOk();

    expect($response->json('data'))->toHaveCount(7);

    $general = collect($response->json('data'))->firstWhere('name', 'General Manager');

    expect($general['roles'])->toBe(['Finance', 'Hotel Admin']);
});

it('creates a role profile from roles', function () {
    $frontDesk = Role::where('name', 'Front Desk')->value('id');

    $this->postJson('/api/role-profiles', ['name' => 'Concierge', 'role_ids' => [$frontDesk]])
        ->assertCreated()
        ->assertJsonPath('data.roles', ['Front Desk']);
});
