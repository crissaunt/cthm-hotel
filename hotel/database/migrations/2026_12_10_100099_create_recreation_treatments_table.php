<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recreation Treatment (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/recreation_treatment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recreation_treatments', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:RT-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('treatment_name');
            $table->integer('duration')->default(60);
            $table->decimal('price', 18, 2)->nullable();
            $table->foreignId('facility_id')->nullable()->constrained('recreation_facilities')->nullOnDelete();
            $table->boolean('disabled')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recreation_treatments');
    }
};
