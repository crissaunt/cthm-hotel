<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * City Ledger Entry (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/city_ledger_entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('city_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('city_ledger_accounts');
            $table->foreignId('property_id')->constrained('properties');
            $table->date('posting_date');
            $table->string('kind', 140)->comment('one of: Invoice | Payment | Credit Note | Adjustment | Write Off');
            $table->foreignId('folio_id')->nullable()->constrained('folios')->nullOnDelete();
            $table->string('invoice_number')->nullable();
            $table->date('invoice_date')->nullable();
            $table->date('due_date')->nullable();
            $table->decimal('debit', 18, 2)->nullable()->default(0);
            $table->decimal('credit', 18, 2)->nullable()->default(0);
            $table->string('reference')->nullable();
            $table->text('notes')->nullable();
            $table->string('idempotency_key')->nullable();
            $table->date('received_on')->nullable();
            $table->foreignId('reverses_id')->nullable()->constrained('city_ledger_entries')->nullOnDelete();
            $table->boolean('disputed')->default(false);
            $table->text('dispute_note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('city_ledger_entries');
    }
};
