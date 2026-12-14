<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Daily KPI Snapshot (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/daily_kpi_snapshot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_kpi_snapshots', function (Blueprint $table) {
            $table->id();
            $table->string('snapshot_key')->nullable()->unique();
            $table->foreignId('property_id')->constrained('properties');
            $table->date('business_date');
            $table->decimal('occupancy_pct', 9, 4)->nullable();
            $table->decimal('adr', 18, 2)->nullable();
            $table->decimal('revpar', 18, 2)->nullable();
            $table->decimal('room_revenue', 18, 2)->nullable();
            $table->decimal('total_revenue', 18, 2)->nullable();
            $table->decimal('collections_total', 18, 2)->nullable();
            $table->decimal('ar_balance', 18, 2)->nullable();
            $table->json('figures')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_kpi_snapshots');
    }
};
