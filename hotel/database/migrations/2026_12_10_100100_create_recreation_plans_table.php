<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recreation Plan (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/recreation_plan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recreation_plans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:RP-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('plan_name');
            $table->foreignId('facility_id')->nullable()->constrained('recreation_facilities')->nullOnDelete();
            $table->string('period', 140)->default('Month')->comment('one of: Day | Week | Month | Year');
            $table->decimal('price', 18, 2)->default(0);
            $table->integer('visit_limit')->nullable()->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recreation_plans');
    }
};
