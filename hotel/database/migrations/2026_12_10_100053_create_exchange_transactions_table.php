<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exchange Transaction (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/exchange_transaction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('session_id')->nullable()->constrained('cashier_sessions')->nullOnDelete();
            $table->foreignId('guest_id')->nullable()->constrained('guests')->nullOnDelete();
            $table->foreignId('folio_id')->nullable()->constrained('folios')->nullOnDelete();
            $table->string('direction', 140)->comment('one of: Buy | Sell');
            $table->string('currency');
            $table->decimal('fx_amount', 18, 6);
            $table->decimal('exchange_rate', 18, 6);
            $table->decimal('local_amount', 18, 2);
            $table->decimal('service_tax', 18, 2)->nullable()->default(0);
            $table->date('business_date');
            $table->foreignId('posted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('posted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_transactions');
    }
};
