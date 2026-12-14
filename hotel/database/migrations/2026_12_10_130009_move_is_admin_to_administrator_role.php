<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin accounts become members of the Administrator role, then the is_admin
 * column goes. Run `php artisan db:seed --class=RbacSeeder` afterwards so the
 * Administrator role holds every permission.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roleId = $this->administratorRoleId();

        DB::table('users')->where('is_admin', true)->pluck('id')->each(
            fn ($userId) => DB::table('role_user')->insertOrIgnore(['user_id' => $userId, 'role_id' => $roleId])
        );

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_admin');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false)->after('password');
        });

        $roleId = DB::table('roles')->where('name', 'Administrator')->value('id');

        if ($roleId !== null) {
            DB::table('users')
                ->whereIn('id', DB::table('role_user')->where('role_id', $roleId)->pluck('user_id'))
                ->update(['is_admin' => true]);
        }
    }

    private function administratorRoleId(): int
    {
        $existing = DB::table('roles')->where('name', 'Administrator')->value('id');

        if ($existing !== null) {
            return (int) $existing;
        }

        $now = now();

        return (int) DB::table('roles')->insertGetId([
            'name' => 'Administrator',
            'description' => 'Full access to everything. Cannot be edited or deleted.',
            'is_system' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
};
