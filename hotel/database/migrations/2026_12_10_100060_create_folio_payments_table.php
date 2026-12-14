<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Folio Payment (child rows of Folio).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/folio_payment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('folio_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('folio_id')->constrained('folios')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->date('posting_date');
            $table->string('payment_kind', 140)->nullable()->default('Payment')->comment('one of: Payment | Advance | Security Deposit | Refund');
            $table->string('mode', 140)->comment('one of: Cash | Foreign Cash | Card | UPI | QRIS | Alipay | WeChat Pay | Bank Transfer | OTA Prepaid | Company Credit | Payment Link | Cheque | Other');
            $table->decimal('amount', 18, 2);
            $table->string('reference')->nullable();
            $table->string('card_network', 140)->nullable()->comment('one of: Visa | Mastercard | RuPay | American Express | Diners Club | Discover | JCB | UnionPay | Maestro | Mir | Elo | Other');
            $table->string('card_last4')->nullable();
            $table->string('currency')->nullable();
            $table->decimal('fx_amount', 18, 6)->nullable();
            $table->decimal('exchange_rate', 18, 6)->nullable()->default(1);
            $table->string('idempotency_key')->nullable();
            $table->foreignId('transaction_code_id')->nullable()->constrained('transaction_codes')->nullOnDelete();
            $table->string('gl_code')->nullable();
            $table->string('refund_of')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('folio_payments');
    }
};
