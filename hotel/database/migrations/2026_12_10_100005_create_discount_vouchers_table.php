<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Discount Voucher (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/discount_voucher.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discount_vouchers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('voucher_code');
            $table->string('discount_type', 140)->nullable()->default('Percent')->comment('one of: Percent | Amount');
            $table->decimal('value', 18, 6);
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->integer('min_nights')->nullable()->default(1);
            $table->integer('max_uses')->nullable()->default(0);
            $table->integer('times_used')->nullable()->default(0);
            $table->boolean('disabled')->default(false);
            $table->timestamps();
            $table->unique(['property_id', 'voucher_code']);  // Kamra names it {property}-{voucher_code}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discount_vouchers');
    }
};
