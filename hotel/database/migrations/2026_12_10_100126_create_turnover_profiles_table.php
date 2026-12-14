<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Turnover Profile (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/turnover_profile.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('turnover_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('profile_name');
            $table->boolean('is_default')->default(false);
            $table->integer('clean_duration_minutes')->nullable()->default(120);
            $table->integer('inspect_duration_minutes')->nullable()->default(30);
            $table->integer('buffer_after_ready_minutes')->nullable()->default(0);
            $table->boolean('same_day_turn_allowed')->default(true);
            $table->boolean('requires_inspection')->default(false);
            $table->string('ready_marked_by', 140)->nullable()->default('Housekeeping')->comment('one of: Housekeeping | Front Desk | Hotel Admin');
            $table->timestamps();
            $table->unique(['property_id', 'profile_name']);  // Kamra names it {property}-{profile_name}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('turnover_profiles');
    }
};
