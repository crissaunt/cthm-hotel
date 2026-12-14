<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SOP Template (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/sop_template.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sop_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('key');
            $table->string('title')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['property_id', 'key']);  // Kamra names it {property}::{key}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sop_templates');
    }
};
