<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Folio Reprint (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/folio_reprint.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('folio_reprints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('folio_id')->constrained('folios');
            $table->string('invoice_number')->nullable();
            $table->string('reprint_of', 140)->nullable()->default('Guest Folio')->comment('one of: Guest Folio | Proforma | Credit Note | Payment Receipt');
            $table->dateTime('printed_on');
            $table->foreignId('printed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason')->nullable();
            $table->integer('revision')->nullable()->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('folio_reprints');
    }
};
