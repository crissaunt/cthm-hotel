<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transaction Code (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/transaction_code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transaction_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('description');
            $table->foreignId('property_id')->nullable()->constrained('properties')->nullOnDelete();
            $table->string('txn_type', 140)->default('Revenue')->comment('one of: Revenue | Payment | Tax | Package | Adjustment');
            $table->string('revenue_group')->nullable();
            $table->string('subgroup')->nullable();
            $table->decimal('default_tax_rate', 9, 4)->nullable()->default(0);
            $table->boolean('is_alcohol')->default(false);
            $table->string('charge_type', 140)->nullable()->comment('one of: Room | Meal Plan | Food & Beverage | Minibar | Laundry | Spa | Taxi | Early Check-in | Late Checkout | Early Departure | Cleaning Fee | Extra Guests | Pet Charge | Room Levy | Discount | Stolen / Damaged Items | Misc | Allowance | Rate Adjustment | Opening Balance');
            $table->boolean('disabled')->default(false);
            $table->string('gl_code')->nullable();
            $table->string('payment_mode')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_codes');
    }
};
