<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recreation Therapist (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/recreation_therapist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recreation_therapists', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:RTH-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('therapist_name');
            $table->boolean('disabled')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recreation_therapists');
    }
};
