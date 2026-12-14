<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hurdle Rate (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/hurdle_rate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hurdle_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('room_type_id')->nullable()->constrained('room_types')->nullOnDelete();
            $table->decimal('occupancy_from', 9, 4);
            $table->decimal('premium_pct', 9, 4)->nullable();
            $table->decimal('min_rate', 18, 2)->nullable();
            $table->boolean('disabled')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hurdle_rates');
    }
};
