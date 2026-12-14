<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recreation Facility (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/recreation_facility.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recreation_facilities', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:FAC-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('facility_name');
            $table->string('category', 140)->default('Gym')->comment('one of: Gym | Pool | Spa | Sauna | Steam | Yoga | Court | Other');
            $table->integer('capacity')->default(1);
            $table->string('access', 140)->default('Both')->comment('one of: Complimentary | Paid | Both');
            $table->decimal('price', 18, 2)->nullable()->default(0);
            $table->string('status', 140)->default('Open')->comment('one of: Open | Maintenance');
            $table->time('opens')->nullable();
            $table->time('closes')->nullable();
            $table->integer('slot_minutes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recreation_facilities');
    }
};
