<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banquet Menu Dish (child rows of Banquet Menu).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/banquet_menu_dish.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banquet_menu_dishes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('banquet_menu_id')->constrained('banquet_menus')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->string('course');
            $table->foreignId('dish_id')->constrained('banquet_dishes');
            $table->string('dish_name')->nullable()->comment('copied from dish.dish_name');
            $table->string('food_type')->nullable()->comment('copied from dish.food_type');
            $table->boolean('is_default')->default(false);
            $table->decimal('supplement_per_pax', 18, 2)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banquet_menu_dishes');
    }
};
