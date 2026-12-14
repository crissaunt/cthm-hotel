<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rate Restriction (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/rate_restriction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rate_restrictions', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:RR-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('restriction_name');
            $table->foreignId('rate_plan_id')->nullable()->constrained('rate_plans')->nullOnDelete();
            $table->foreignId('room_type_id')->nullable()->constrained('room_types')->nullOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->string('days_of_week')->nullable();
            $table->integer('min_nights')->nullable();
            $table->integer('max_nights')->nullable();
            $table->boolean('closed_to_arrival')->default(false);
            $table->boolean('closed_to_departure')->default(false);
            $table->boolean('stop_sell')->default(false);
            $table->boolean('disabled')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rate_restrictions');
    }
};
