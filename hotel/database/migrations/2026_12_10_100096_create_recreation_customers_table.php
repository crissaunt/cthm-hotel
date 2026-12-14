<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recreation Customer (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/recreation_customer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recreation_customers', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:RC-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('full_name');
            $table->string('phone')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recreation_customers');
    }
};
