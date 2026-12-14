<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sellable Unit Room (child rows of Sellable Unit).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/sellable_unit_room.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sellable_unit_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sellable_unit_id')->constrained('sellable_units')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->foreignId('room_id')->constrained('rooms');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sellable_unit_rooms');
    }
};
