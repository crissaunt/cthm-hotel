<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The stock ledger: one row for every receipt, wastage, count or opening balance at an outlet.
 * balance_after is the on-hand quantity straight after the movement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fb_stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('fb_outlet_id')->constrained('fb_outlets');
            $table->foreignId('ingredient_id')->constrained('ingredients');
            $table->string('reason', 20)->comment('one of: Opening | Received | Wastage | Count');
            $table->decimal('qty_change', 18, 3);
            $table->decimal('balance_after', 18, 3);
            $table->decimal('cost_per_unit', 18, 2)->nullable();
            $table->string('supplier', 120)->nullable();
            $table->string('note', 500)->nullable();
            $table->string('recorded_by', 255);
            $table->timestamps();

            $table->index(['fb_outlet_id', 'ingredient_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fb_stock_movements');
    }
};
