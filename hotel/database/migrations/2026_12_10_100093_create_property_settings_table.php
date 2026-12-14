<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Property Setting (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/property_setting.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('setting_key');
            $table->text('value')->nullable();
            $table->timestamps();
            $table->unique(['property_id', 'setting_key']);  // Kamra names it {property}::{setting_key}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_settings');
    }
};
