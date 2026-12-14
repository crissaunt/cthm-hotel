<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cancellation Tier (child rows of Property).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/cancellation_tier.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cancellation_tiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->integer('days_before');
            $table->decimal('charge_pct', 9, 4);
            $table->string('label')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cancellation_tiers');
    }
};
