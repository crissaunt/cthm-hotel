<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Menu Item Ingredient (child rows of Banquet Dish, Ingredient, Menu Item, Menu Modifier Option).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/menu_item_ingredient.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_item_ingredients', function (Blueprint $table) {
            $table->id();
            $table->morphs('parent');
            $table->string('parent_field', 140)->comment('Table field on the parent: Banquet Dish.recipe, Ingredient.recipe, Menu Item.recipe, Menu Modifier Option.ingredients');
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->foreignId('ingredient_id')->constrained('ingredients');
            $table->decimal('qty', 18, 6);
            $table->string('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_item_ingredients');
    }
};
