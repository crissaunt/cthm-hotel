<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An outlet has a type (restaurant, bar, room service, cafe) and the tax its sales carry, in percent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fb_outlets', function (Blueprint $table) {
            $table->string('type', 40)->default('Restaurant')->after('name');
            $table->decimal('tax_percent', 5, 2)->default(0)->after('type');
        });
    }

    public function down(): void
    {
        Schema::table('fb_outlets', function (Blueprint $table) {
            $table->dropColumn(['type', 'tax_percent']);
        });
    }
};
