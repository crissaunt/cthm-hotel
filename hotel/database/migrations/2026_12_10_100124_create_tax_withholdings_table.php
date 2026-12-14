<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tax Withheld (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/tax_withheld.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_withholdings', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: TWH-.#####');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('account_id')->constrained('city_ledger_accounts');
            $table->string('company')->nullable();
            $table->foreignId('folio_id')->constrained('folios');
            $table->string('invoice_number')->nullable();
            $table->foreignId('payment_id')->nullable()->constrained('city_ledger_entries')->nullOnDelete();
            $table->foreignId('entry_id')->nullable()->constrained('city_ledger_entries')->nullOnDelete();
            $table->string('tax_code')->nullable();
            $table->string('tax_label')->nullable();
            $table->decimal('rate', 9, 4)->nullable();
            $table->decimal('amount', 18, 2);
            $table->date('withheld_on')->nullable();
            $table->string('status', 140)->nullable()->default('Awaiting Certificate')->comment('one of: Awaiting Certificate | Certificate Received | Reversed');
            $table->string('certificate_number')->nullable();
            $table->string('certificate_period')->nullable();
            $table->date('certificate_received_on')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_withholdings');
    }
};
