<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Revenue Budget (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/revenue_budget.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('revenue_budgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('period');
            $table->decimal('room_revenue_target', 18, 2)->nullable();
            $table->decimal('occupancy_target', 9, 4)->nullable();
            $table->decimal('adr_target', 18, 2)->nullable();
            $table->decimal('revpar_target', 18, 2)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('revenue_budgets');
    }
};
