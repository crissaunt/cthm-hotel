<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sellable Unit (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/sellable_unit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sellable_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('unit_name');
            $table->string('unit_kind', 140)->default('individual')->comment('one of: individual | whole_property | composite');
            $table->boolean('is_active')->default(true);
            $table->foreignId('room_type_id')->constrained('room_types');
            $table->string('competition_group');
            $table->boolean('is_auto_assignable')->default(true);
            $table->integer('base_occupancy')->nullable()->default(2);
            $table->integer('max_occupants')->nullable();
            $table->integer('turnover_buffer_hours')->nullable()->default(0);
            $table->longText('external_ids')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['property_id', 'unit_name']);  // Kamra names it {property}-{unit_name}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sellable_units');
    }
};
