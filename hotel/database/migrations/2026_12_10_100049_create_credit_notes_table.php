<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credit Note (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/credit_note.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('folio_id')->constrained('folios');
            $table->string('original_invoice');
            $table->string('credit_note_number')->nullable();
            $table->date('issue_date');
            $table->decimal('amount', 18, 2);
            $table->decimal('tax_amount', 18, 2)->nullable()->default(0);
            $table->text('reason');
            $table->string('status', 140)->nullable()->default('Issued')->comment('one of: Issued | Cancelled');
            $table->foreignId('issued_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_notes');
    }
};
