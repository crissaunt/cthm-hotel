<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Models\RoleProfile;
use App\Support\Access\PermissionCatalogue;
use App\Support\Access\RoleDefinitions;
use Illuminate\Database\Seeder;

/**
 * Idempotent. Permissions and the Administrator role are always synced.
 * Other roles and profiles get their starting grants only when first created,
 * so edits made in the app are kept. A permission added to the catalogue later
 * is granted once to the existing roles whose definition lists it, together with
 * the permissions it needs (PermissionCatalogue::prerequisites()).
 */
class RbacSeeder extends Seeder
{
    public function run(): void
    {
        $newKeys = [];

        foreach (PermissionCatalogue::all() as $key => $description) {
            $permission = Permission::updateOrCreate(['key' => $key], ['description' => $description]);

            if ($permission->wasRecentlyCreated) {
                $newKeys[] = $key;
            }
        }

        foreach (RoleDefinitions::roles() as $name => $definition) {
            $isSystem = $name === RoleDefinitions::SYSTEM_ROLE;

            $role = Role::firstOrCreate(
                ['name' => $name],
                ['description' => $definition['description'], 'is_system' => $isSystem],
            );

            if ($role->wasRecentlyCreated || $isSystem) {
                $keys = $isSystem ? PermissionCatalogue::keys() : $definition['permissions'];
                $role->permissions()->sync(Permission::whereIn('key', $keys)->pluck('id'));
            } elseif ($grant = array_intersect($definition['permissions'], $newKeys)) {
                $prerequisites = array_merge(...array_map(fn (string $key) => PermissionCatalogue::prerequisites()[$key] ?? [], array_values($grant)));
                $role->permissions()->syncWithoutDetaching(Permission::whereIn('key', [...$grant, ...$prerequisites])->pluck('id'));
            }
        }

        foreach (RoleDefinitions::profiles() as $name => $roleNames) {
            $profile = RoleProfile::firstOrCreate(['name' => $name]);

            if ($profile->wasRecentlyCreated) {
                $profile->roles()->sync(Role::whereIn('name', $roleNames)->pluck('id'));
            }
        }
    }
}
