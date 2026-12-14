<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rate Guardrail (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/rate_guardrail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rate_guardrails', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:GUARD-{####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('room_type_id')->nullable()->constrained('room_types')->nullOnDelete();
            $table->decimal('floor_price', 18, 2);
            $table->decimal('ceiling_price', 18, 2);
            $table->string('days_of_week')->nullable();
            $table->boolean('disabled')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rate_guardrails');
    }
};
