<?php

use App\Models\Permission;
use App\Support\Access\PermissionCatalogue;
use App\Support\Access\RoleDefinitions;
use Database\Seeders\RbacSeeder;

it('seeds every catalogue permission exactly once, even when run twice', function () {
    (new RbacSeeder)->run();
    (new RbacSeeder)->run();

    expect(Permission::query()->count())->toBe(count(PermissionCatalogue::keys()));
});

it('uses dotted keys that the middleware can reference', function () {
    foreach (PermissionCatalogue::keys() as $key) {
        expect($key)->toMatch('/^[a-z_]+\.[a-z_]+$/');
    }
});

it('grants fb.view to F&B Manager with the properties.view it depends on', function () {
    $permissions = RoleDefinitions::roles()['F&B Manager']['permissions'];

    expect($permissions)->toContain('fb.view', 'properties.view');
    expect(PermissionCatalogue::prerequisites()['fb.view'])->toContain('properties.view');
});

it('only refers to catalogue keys in starting role grants', function () {
    foreach (RoleDefinitions::roles() as $definition) {
        foreach ($definition['permissions'] as $key) {
            expect(PermissionCatalogue::keys())->toContain($key);
        }
    }
});
