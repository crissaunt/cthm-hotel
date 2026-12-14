<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unit Owner Room Type (child rows of Unit Owner).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/unit_owner_room_type.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unit_owner_room_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_owner_id')->constrained('unit_owners')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->foreignId('room_type_id')->constrained('room_types');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unit_owner_room_types');
    }
};
