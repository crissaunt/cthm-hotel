<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A line on a check. The name and price are copied from the menu when the line is added,
 * so later menu edits do not change a bill already running. kot_sent_at is set once the
 * line has gone to the kitchen; after that it can no longer be changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fb_check_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fb_check_id')->constrained('fb_checks')->cascadeOnDelete();
            $table->foreignId('fb_menu_item_id')->constrained('fb_menu_items');
            $table->string('item_name');
            $table->decimal('unit_price', 18, 2);
            $table->unsignedSmallInteger('quantity');
            $table->timestamp('kot_sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fb_check_items');
    }
};
