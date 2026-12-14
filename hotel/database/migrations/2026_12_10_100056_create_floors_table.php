<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Floor (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/floor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('floors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('floor_name');
            $table->integer('sort_order')->nullable()->default(0);
            $table->boolean('disabled')->default(false);
            $table->timestamps();
            $table->unique(['property_id', 'floor_name']);  // Kamra names it {property}-{floor_name}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('floors');
    }
};
