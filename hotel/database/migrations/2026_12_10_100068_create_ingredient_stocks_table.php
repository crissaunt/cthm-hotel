<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ingredient Stock (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/ingredient_stock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ingredient_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('outlet_id')->constrained('pos_outlets');
            $table->foreignId('ingredient_id')->constrained('ingredients');
            $table->decimal('qty_on_hand', 18, 6)->nullable();
            $table->decimal('par_level', 18, 6)->nullable();
            $table->dateTime('last_counted_at')->nullable();
            $table->foreignId('last_counted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['outlet_id', 'ingredient_id']);  // Kamra names it {outlet}::{ingredient}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ingredient_stocks');
    }
};
