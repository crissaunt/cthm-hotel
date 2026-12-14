<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banquet Menu (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/banquet_menu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banquet_menus', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:BMENU-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('menu_name');
            $table->string('menu_code')->nullable();
            $table->string('meal_period', 140)->nullable()->default('Dinner')->comment('one of: Breakfast | Brunch | Lunch | Hi-Tea | Dinner | All Day | Snacks');
            $table->string('food_type', 140)->nullable()->default('Veg')->comment('one of: Veg | Non-Veg | Mixed | Jain | Vegan');
            $table->string('service_style', 140)->nullable()->default('Buffet')->comment('one of: Buffet | Plated | Family Style | Live Counter | Boxed | Cocktail');
            $table->string('cuisine')->nullable();
            $table->decimal('rate_per_pax', 18, 2);
            $table->integer('min_pax')->nullable();
            $table->decimal('gst_rate', 9, 4)->nullable()->default(5);
            $table->boolean('rates_include_tax')->default(false);
            $table->text('inclusions')->nullable();
            $table->text('exclusions')->nullable();
            $table->boolean('disabled')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banquet_menus');
    }
};
