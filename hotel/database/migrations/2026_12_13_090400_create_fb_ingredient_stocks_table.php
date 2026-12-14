<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How much of each ingredient an outlet holds, its par level (the amount to keep on hand)
 * and when it was last counted. Every change to qty_on_hand is also recorded in fb_stock_movements.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fb_ingredient_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('fb_outlet_id')->constrained('fb_outlets');
            $table->foreignId('ingredient_id')->constrained('ingredients');
            $table->decimal('qty_on_hand', 18, 3)->default(0);
            $table->decimal('par_level', 18, 3)->nullable();
            $table->timestamp('last_counted_at')->nullable();
            $table->timestamps();

            $table->unique(['fb_outlet_id', 'ingredient_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fb_ingredient_stocks');
    }
};
