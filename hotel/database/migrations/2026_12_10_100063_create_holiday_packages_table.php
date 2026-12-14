<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Holiday Package (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/holiday_package.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('holiday_packages', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:PKG-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('package_name');
            $table->foreignId('room_type_id')->nullable()->constrained('room_types')->nullOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->integer('package_nights')->default(3);
            $table->decimal('extra_night_percent', 9, 4)->nullable()->default(100);
            $table->decimal('extra_night_price', 18, 2)->nullable();
            $table->decimal('price_1_pax', 18, 2)->nullable();
            $table->decimal('price_2_pax', 18, 2);
            $table->decimal('price_3_pax', 18, 2)->nullable();
            $table->decimal('price_4_pax', 18, 2)->nullable();
            $table->decimal('price_5_pax', 18, 2)->nullable();
            $table->decimal('extra_adult_price', 18, 2)->nullable();
            $table->decimal('child_price', 18, 2)->nullable();
            $table->string('flyer_image', 2048)->nullable()->comment('file path');
            $table->string('ota_strategy', 140)->nullable()->default('Markup')->comment('one of: Markup | Stop Sell | None');
            $table->decimal('ota_daily_rate', 18, 2)->nullable();
            $table->decimal('advance_percent', 9, 4)->nullable()->default(50);
            $table->boolean('non_refundable')->default(true);
            $table->text('inclusions')->nullable();
            $table->integer('priority')->nullable()->default(20);
            $table->integer('minimum_nights')->nullable()->default(3);
            $table->boolean('disabled')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('holiday_packages');
    }
};
