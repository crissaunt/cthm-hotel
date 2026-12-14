<?php

namespace Tests\Support;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Str;

/**
 * Helpers shared by feature tests: seeded access rows and sample data.
 */
final class Access
{
    /**
     * A user whose only access comes from a fresh role holding the given permission keys.
     *
     * @param  list<string>  $permissions
     */
    public static function userWith(array $permissions, bool $active = true): User
    {
        (new RbacSeeder)->run();

        $user = User::factory()->create(['is_active' => $active]);

        $role = Role::create(['name' => 'Test '.Str::random(8)]);
        $role->permissions()->sync(Permission::query()->whereIn('key', $permissions)->pluck('id'));

        $user->roles()->attach($role);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function propertyPayload(array $overrides = []): array
    {
        return array_merge([
            'property_name' => 'Cebu Harbour Hotel',
            'short_code' => 'CHH',
            'country' => 'Philippines',
            'timezone' => 'Asia/Manila',
            'currency' => 'PHP',
            'checkin_time' => '14:00',
            'checkout_time' => '12:00',
            'locale' => 'en-PH',
        ], $overrides);
    }
}
