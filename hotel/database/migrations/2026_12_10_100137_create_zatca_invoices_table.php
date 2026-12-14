<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ZATCA Invoice (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/zatca_invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zatca_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('document_type', 140)->nullable()->default('Invoice')->comment('one of: Invoice | Credit Note');
            $table->string('invoice_kind', 140)->nullable()->default('Simplified')->comment('one of: Simplified | Standard');
            $table->string('invoice_number');
            $table->string('billing_reference')->nullable();
            $table->string('source_doctype', 140)->nullable()->comment('DocType name');
            $table->unsignedBigInteger('source_name')->nullable()->comment('id in the table named by source_doctype');
            $table->dateTime('issued_on')->nullable();
            $table->string('status', 140)->nullable()->default('Generated')->comment('one of: Generated | Reported | Cleared | Rejected');
            $table->string('currency')->nullable();
            $table->decimal('tax_exclusive', 18, 2)->nullable();
            $table->decimal('vat_total', 18, 2)->nullable();
            $table->decimal('tax_inclusive', 18, 2)->nullable();
            $table->string('uuid')->nullable()->unique();
            $table->integer('icv')->nullable();
            $table->string('invoice_hash')->nullable();
            $table->string('previous_hash')->nullable();
            $table->longText('qr')->nullable();
            $table->text('reason')->nullable();
            $table->longText('xml')->nullable();
            $table->longText('zatca_response')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zatca_invoices');
    }
};
