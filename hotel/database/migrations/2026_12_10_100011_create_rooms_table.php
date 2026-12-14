<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Room (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/room.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('room_number');
            $table->foreignId('room_type_id')->constrained('room_types');
            $table->string('floor')->nullable();
            $table->string('housekeeping_status', 140)->nullable()->default('Clean')->comment('one of: Clean | Dirty | Inspected | Ready | Out of Order');
            $table->string('occupancy_status', 140)->nullable()->default('Vacant')->comment('one of: Vacant | Occupied');
            $table->text('notes')->nullable();
            $table->boolean('accessible')->default(false);
            $table->text('accessibility_features')->nullable();
            $table->foreignId('connects_to_id')->nullable()->constrained('rooms')->nullOnDelete();
            $table->timestamps();
            $table->unique(['property_id', 'room_number']);  // Kamra names it {property}-{room_number}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rooms');
    }
};
