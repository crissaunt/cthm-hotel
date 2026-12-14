<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banquet Selection (child rows of Venue Booking).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/banquet_selection.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banquet_selections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('venue_booking_id')->constrained('venue_bookings')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->foreignId('banquet_menu_id')->constrained('banquet_menus');
            $table->string('course')->nullable();
            $table->foreignId('dish_id')->nullable()->constrained('banquet_dishes')->nullOnDelete();
            $table->string('dish_name');
            $table->string('food_type')->nullable();
            $table->string('kitchen')->nullable();
            $table->decimal('supplement_per_pax', 18, 2)->nullable();
            $table->decimal('cost_per_portion', 18, 2)->nullable();
            $table->decimal('portion_per_pax', 18, 6)->nullable()->default(1);
            $table->string('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banquet_selections');
    }
};
