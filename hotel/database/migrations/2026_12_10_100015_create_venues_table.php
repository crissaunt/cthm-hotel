<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Venue (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/venue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('venues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('venue_name');
            $table->string('venue_code')->nullable();
            $table->string('venue_type', 140)->nullable()->default('Banquet Hall')->comment('one of: Banquet Hall | Lawn | Poolside | Rooftop | Board Room | Conference Hall | Restaurant | Other');
            $table->integer('capacity')->nullable();
            $table->integer('min_capacity')->nullable();
            $table->integer('area_sqft')->nullable();
            $table->decimal('base_price', 18, 2)->nullable();
            $table->decimal('hourly_rate', 18, 2)->nullable();
            $table->decimal('min_hours', 18, 6)->nullable()->default(4);
            $table->decimal('gst_rate', 9, 4)->nullable()->default(18);
            $table->boolean('rates_include_tax')->default(false);
            $table->text('setup_styles')->nullable();
            $table->string('floor_plan', 2048)->nullable()->comment('file path');
            $table->text('layout_note')->nullable();
            $table->decimal('running_cost', 18, 2)->nullable();
            $table->text('amenities')->nullable();
            $table->boolean('disabled')->default(false);
            $table->timestamps();
            $table->unique(['property_id', 'venue_name']);  // Kamra names it {property}-{venue_name}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('venues');
    }
};
