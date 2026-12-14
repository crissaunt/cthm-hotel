<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cashier Transaction (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/cashier_transaction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('session_id')->constrained('cashier_sessions');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('kind', 140)->comment('one of: Payment | Refund | Paid Out | Drop | Petty Cash | Exchange');
            $table->string('mode', 140)->nullable()->default('Cash')->comment('one of: Cash | Foreign Cash | Card | UPI | QRIS | Alipay | WeChat Pay | Bank Transfer | OTA Prepaid | Company Credit | Payment Link | Other');
            $table->decimal('amount', 18, 2);
            $table->date('business_date');
            $table->foreignId('folio_id')->nullable()->constrained('folios')->nullOnDelete();
            $table->foreignId('pos_order_id')->nullable()->constrained('pos_orders')->nullOnDelete();
            $table->string('reference')->nullable();
            $table->string('card_network', 140)->nullable()->comment('one of: Visa | Mastercard | RuPay | American Express | Diners Club | Discover | JCB | UnionPay | Maestro | Mir | Elo | Other');
            $table->string('card_last4')->nullable();
            $table->foreignId('posted_by_id')->constrained('users');
            $table->dateTime('posted_at');
            $table->text('notes')->nullable();
            $table->foreignId('outlet_id')->nullable()->constrained('pos_outlets')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_transactions');
    }
};
