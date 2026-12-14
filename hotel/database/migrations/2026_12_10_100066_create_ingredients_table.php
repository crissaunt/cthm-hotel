<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ingredient (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/ingredient.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ingredients', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:ING-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('ingredient_name');
            $table->string('category')->nullable();
            $table->string('uom')->default('kg');
            $table->string('buy_uom')->nullable();
            $table->decimal('buy_size', 18, 6)->nullable();
            $table->decimal('cost_per_unit', 18, 2)->nullable();
            $table->decimal('gst_rate', 9, 4)->nullable()->default(5);
            $table->boolean('is_active')->default(true);
            $table->boolean('unit_locked')->default(false);
            $table->boolean('is_made')->default(false);
            $table->decimal('batch_qty', 18, 6)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ingredients');
    }
};
