<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Room Type (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/room_type.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('room_type_code');
            $table->string('room_type_name');
            $table->string('listing_slug')->nullable();
            $table->string('room_category', 140)->nullable()->default('Private')->comment('one of: Villa | Private | Shared');
            $table->text('description')->nullable();
            $table->string('location_name')->nullable();
            $table->string('location_slug')->nullable();
            $table->text('location_address')->nullable();
            $table->string('google_maps_url')->nullable();
            $table->decimal('latitude', 18, 6)->nullable();
            $table->decimal('longitude', 18, 6)->nullable();
            $table->decimal('base_price', 18, 2);
            $table->integer('base_occupancy')->nullable()->default(2);
            $table->decimal('single_occupancy_price', 18, 2)->nullable();
            $table->decimal('extra_adult_price', 18, 2)->nullable();
            $table->decimal('extra_bed_price', 18, 2)->nullable();
            $table->integer('max_extra_beds')->nullable()->default(0);
            $table->integer('small_group_max_adults')->nullable();
            $table->decimal('small_group_price_per_adult', 18, 2)->nullable();
            $table->string('small_group_days')->nullable();
            $table->boolean('small_group_whole_stay')->default(false);
            $table->decimal('room_levy_amount', 18, 2)->nullable();
            $table->integer('free_child_age')->nullable()->default(5);
            $table->integer('child_age_limit')->nullable()->default(11);
            $table->decimal('child_price', 18, 2)->nullable();
            $table->boolean('children_within_base_occupancy')->default(false);
            $table->decimal('tax_percent', 9, 4)->nullable();
            $table->integer('adults_capacity')->nullable()->default(2);
            $table->integer('children_capacity')->nullable()->default(1);
            $table->integer('max_total_occupants')->nullable();
            $table->string('bed_type', 140)->nullable()->comment('one of: King | Queen | Twin | Double | Single');
            $table->string('room_view')->nullable();
            $table->boolean('smoking_allowed')->default(false);
            $table->string('air_conditioning', 140)->nullable()->default('Non AC')->comment('one of: AC | Non AC');
            $table->string('bathroom', 140)->nullable()->default('Attached')->comment('one of: Attached | Common');
            $table->boolean('kitchen')->default(false);
            $table->text('amenities')->nullable();
            $table->string('image', 2048)->nullable()->comment('file path');
            $table->boolean('disabled')->default(false);
            $table->decimal('overbooking_pct', 9, 4)->nullable();
            $table->timestamps();
            $table->unique(['property_id', 'room_type_code']);  // Kamra names it {property}-{room_type_code}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_types');
    }
};
