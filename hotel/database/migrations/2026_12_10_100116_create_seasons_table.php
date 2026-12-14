<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Season (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/season.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seasons', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:SEA-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('season_name');
            $table->foreignId('room_type_id')->nullable()->constrained('room_types')->nullOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->string('adjustment_type', 140)->nullable()->default('Percent')->comment('one of: Percent | Amount | Absolute');
            $table->decimal('adjustment_value', 18, 6)->nullable();
            $table->integer('priority')->nullable()->default(0);
            $table->integer('minimum_nights')->nullable();
            $table->boolean('non_refundable')->default(false);
            $table->boolean('full_payment')->default(false);
            $table->decimal('advance_percent', 9, 4)->nullable();
            $table->boolean('no_small_group')->default(false);
            $table->boolean('is_holiday')->default(false);
            $table->boolean('disabled')->default(false);
            $table->string('days_of_week')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seasons');
    }
};
