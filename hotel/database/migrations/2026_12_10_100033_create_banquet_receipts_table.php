<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banquet Receipt (child rows of Venue Booking).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/banquet_receipt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banquet_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('venue_booking_id')->constrained('venue_bookings')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->date('receipt_date')->nullable();
            $table->string('kind', 140)->nullable()->default('Advance')->comment('one of: Advance | Payment | Security Deposit | Refund');
            $table->string('mode', 140)->nullable()->default('Bank Transfer')->comment('one of: Cash | Card | UPI | QRIS | Alipay | WeChat Pay | Bank Transfer | Cheque | Other | Payment Link');
            $table->decimal('amount', 18, 2)->nullable();
            $table->string('reference')->nullable();
            $table->foreignId('received_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banquet_receipts');
    }
};
