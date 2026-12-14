<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meal Plan (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/meal_plan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meal_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('code', 140)->comment('one of: EP | CP | MAP | AP');
            $table->string('label')->nullable();
            $table->decimal('price_per_adult', 18, 2)->nullable();
            $table->decimal('price_per_child', 18, 2)->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('disabled')->default(false);
            $table->timestamps();
            $table->unique(['property_id', 'code']);  // Kamra names it {property}-{code}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meal_plans');
    }
};
