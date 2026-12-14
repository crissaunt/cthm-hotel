<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Room Asset Room (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/room_asset_room.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_asset_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('room_id')->constrained('rooms');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_asset_rooms');
    }
};
