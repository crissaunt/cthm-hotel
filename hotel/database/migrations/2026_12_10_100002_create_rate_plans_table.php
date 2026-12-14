<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rate Plan (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/rate_plan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rate_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('rate_plan_name');
            $table->string('code')->nullable();
            $table->string('modifier_type', 140)->nullable()->default('Percent')->comment('one of: Percent | Amount | Absolute');
            $table->decimal('modifier_value', 18, 6)->nullable();
            $table->text('cancellation_policy')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('disabled')->default(false);
            $table->string('billing_basis', 140)->nullable()->default('Nightly')->comment('one of: Nightly | Hourly | Block');
            $table->decimal('hourly_rate', 18, 2)->nullable();
            $table->decimal('min_hours', 18, 6)->nullable()->default(1);
            $table->decimal('block_hours', 18, 6)->nullable()->default(3);
            $table->decimal('block_rate', 18, 2)->nullable();
            $table->timestamps();
            $table->unique(['property_id', 'code']);  // Kamra names it {property}-{code}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rate_plans');
    }
};
