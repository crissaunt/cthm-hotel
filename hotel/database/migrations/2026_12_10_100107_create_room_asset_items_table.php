<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Room Asset Item (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/room_asset_item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_asset_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('item_name');
            $table->string('group_name')->nullable();
            $table->integer('sort_order')->nullable();
            $table->boolean('disabled')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_asset_items');
    }
};
