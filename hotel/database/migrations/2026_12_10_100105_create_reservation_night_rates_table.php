<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reservation Night Rate (child rows of Reservation).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/reservation_night_rate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservation_night_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->constrained('reservations')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->date('stay_date');
            $table->decimal('rate', 18, 2)->nullable();
            $table->decimal('gst_rate', 9, 4)->nullable();
            $table->decimal('meal_amount', 18, 2)->nullable();
            $table->decimal('demand_premium_pct', 9, 4)->nullable();
            $table->decimal('hand_price', 18, 2)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_night_rates');
    }
};
