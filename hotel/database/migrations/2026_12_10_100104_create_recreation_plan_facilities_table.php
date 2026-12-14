<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recreation Plan Facility (child rows of Recreation Plan).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/recreation_plan_facility.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recreation_plan_facilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recreation_plan_id')->constrained('recreation_plans')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->foreignId('facility_id')->constrained('recreation_facilities');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recreation_plan_facilities');
    }
};
