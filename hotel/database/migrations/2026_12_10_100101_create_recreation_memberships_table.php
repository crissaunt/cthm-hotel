<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recreation Membership (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/recreation_membership.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recreation_memberships', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:RM-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('customer_id')->constrained('recreation_customers');
            $table->string('customer_name')->nullable();
            $table->foreignId('plan_id')->constrained('recreation_plans');
            $table->string('plan_name')->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('status', 140)->default('Active')->comment('one of: Active | Expired | Cancelled');
            $table->integer('visits_used')->nullable()->default(0);
            $table->decimal('amount', 18, 2)->nullable()->default(0);
            $table->boolean('paid')->default(false);
            $table->string('payment_mode')->nullable();
            $table->foreignId('renewed_from_id')->nullable()->constrained('recreation_memberships')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recreation_memberships');
    }
};
