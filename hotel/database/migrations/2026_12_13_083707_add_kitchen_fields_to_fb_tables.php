<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen display: each menu item belongs to a station (Kitchen, Tandoor, Grill, Fryer or Bar),
 * and a check line is marked served once the kitchen has finished it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fb_menu_items', function (Blueprint $table) {
            $table->string('station', 40)->default('Kitchen')->after('name');
        });

        Schema::table('fb_check_items', function (Blueprint $table) {
            $table->timestamp('served_at')->nullable()->after('kot_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('fb_check_items', function (Blueprint $table) {
            $table->dropColumn('served_at');
        });

        Schema::table('fb_menu_items', function (Blueprint $table) {
            $table->dropColumn('station');
        });
    }
};
