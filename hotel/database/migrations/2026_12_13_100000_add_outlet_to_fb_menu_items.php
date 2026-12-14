<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A menu item is sold at one outlet, for example the poolside bar or the terrace restaurant.
 * Items without an outlet are sold everywhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fb_menu_items', function (Blueprint $table) {
            $table->foreignId('fb_outlet_id')->nullable()->after('fb_menu_category_id')->constrained('fb_outlets')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('fb_menu_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fb_outlet_id');
        });
    }
};
