<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Folio Ledger Entry (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/folio_ledger_entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('folio_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('folio_id')->constrained('folios');
            $table->string('ledger', 140)->default('Guest')->comment('one of: Guest | Deposit | AR | Package');
            $table->date('business_date');
            $table->foreignId('transaction_code_id')->nullable()->constrained('transaction_codes')->nullOnDelete();
            $table->string('description')->nullable();
            $table->decimal('debit', 18, 2)->nullable()->default(0);
            $table->decimal('credit', 18, 2)->nullable()->default(0);
            $table->foreignId('cashier_id')->nullable()->constrained('cashiers')->nullOnDelete();
            $table->foreignId('session_id')->nullable()->constrained('cashier_sessions')->nullOnDelete();
            $table->foreignId('reversal_of_id')->nullable()->constrained('folio_ledger_entries')->nullOnDelete();
            $table->string('source_doctype')->nullable();
            $table->string('source_name')->nullable();
            $table->foreignId('posted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('posted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('folio_ledger_entries');
    }
};
