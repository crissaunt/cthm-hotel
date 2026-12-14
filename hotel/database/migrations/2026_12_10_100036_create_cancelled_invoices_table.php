<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cancelled Invoice (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/cancelled_invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cancelled_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('folio_id')->constrained('folios');
            $table->string('invoice_number');
            $table->decimal('grand_total', 18, 2)->nullable();
            $table->dateTime('cancelled_on')->nullable();
            $table->text('reason');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cancelled_invoices');
    }
};
