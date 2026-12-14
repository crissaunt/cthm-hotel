<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banquet Dish (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/banquet_dish.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banquet_dishes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:BDISH-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('dish_name');
            $table->string('course_type', 140)->nullable()->default('Main Course')->comment('one of: Welcome Drink | Starters | Soup | Salad | Main Course | Breads | Rice | Accompaniments | Live Counter | Dessert | Beverage | Other');
            $table->string('food_type', 140)->nullable()->default('Veg')->comment('one of: Veg | Non-Veg | Jain | Vegan | Egg');
            $table->string('kitchen', 140)->nullable()->default('Main Kitchen')->comment('one of: Main Kitchen | Tandoor | Chinese | Continental | Bakery | Cold Kitchen | Live Counter | Outsourced');
            $table->decimal('portion_per_pax', 18, 6)->nullable()->default(1);
            $table->string('allergens')->nullable();
            $table->decimal('cost_per_portion', 18, 2)->nullable();
            $table->text('description')->nullable();
            $table->boolean('disabled')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banquet_dishes');
    }
};
