<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Petty Cash Voucher (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/petty_cash_voucher.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('petty_cash_vouchers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('session_id')->constrained('cashier_sessions');
            $table->date('voucher_date');
            $table->string('payee');
            $table->string('category', 140)->nullable()->default('Miscellaneous')->comment('one of: Supplies | Maintenance | Transport | Staff Welfare | Miscellaneous');
            $table->decimal('amount', 18, 2);
            $table->text('reason');
            $table->foreignId('approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 140)->nullable()->default('Posted')->comment('one of: Posted | Cancelled');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('petty_cash_vouchers');
    }
};
