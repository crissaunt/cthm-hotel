<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Folio Charge (child rows of Folio).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/folio_charge.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('folio_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('folio_id')->constrained('folios')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->date('posting_date');
            $table->date('stay_date')->nullable();
            $table->string('charge_type', 140)->comment('one of: Room | Meal Plan | Food & Beverage | Minibar | Laundry | Spa | Taxi | Early Check-in | Late Checkout | Early Departure | Cleaning Fee | Extra Guests | Pet Charge | Room Levy | Discount | Stolen / Damaged Items | Misc | Allowance | Rate Adjustment | Opening Balance');
            $table->foreignId('transaction_code_id')->nullable()->constrained('transaction_codes')->nullOnDelete();
            $table->string('gl_code')->nullable();
            $table->string('corrects_row')->nullable();
            $table->string('idempotency_key')->nullable();
            $table->string('levy_link')->nullable();
            $table->string('description')->nullable();
            $table->string('allowance_serial')->nullable();
            $table->decimal('qty', 18, 6)->nullable()->default(1);
            $table->decimal('rate', 18, 2)->nullable();
            $table->decimal('amount', 18, 2);
            $table->decimal('gst_rate', 9, 4)->nullable();
            $table->decimal('gst_amount', 18, 2)->nullable();
            $table->decimal('total', 18, 2)->nullable();
            $table->boolean('auto_posted')->default(false);
            $table->boolean('is_alcohol')->default(false);
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $table->string('reversal_of')->nullable();
            $table->text('void_reason')->nullable();
            $table->foreignId('voided_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('folio_charges');
    }
};
