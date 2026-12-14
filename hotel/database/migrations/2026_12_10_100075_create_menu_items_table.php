<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Menu Item (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/menu_item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_items', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:MI-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('outlet_id')->constrained('pos_outlets');
            $table->string('item_name');
            $table->string('category')->nullable();
            $table->decimal('price', 18, 2);
            $table->boolean('is_veg')->default(false);
            $table->boolean('available')->default(true);
            $table->boolean('is_alcohol')->default(false);
            $table->string('image', 2048)->nullable()->comment('file path');
            $table->text('description')->nullable();
            $table->string('course')->nullable()->default('Main');
            $table->string('allergens')->nullable();
            $table->string('prep_station')->nullable()->default('Kitchen');
            $table->foreignId('stock_ingredient_id')->nullable()->constrained('ingredients')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_items');
    }
};
