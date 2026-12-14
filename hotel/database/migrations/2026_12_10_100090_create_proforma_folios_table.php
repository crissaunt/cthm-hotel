<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proforma Folio (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/proforma_folio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proforma_folios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('folio_id')->constrained('folios');
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $table->dateTime('generated_on');
            $table->foreignId('generated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('grand_total', 18, 2)->nullable();
            $table->decimal('balance', 18, 2)->nullable();
            $table->longText('payload')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proforma_folios');
    }
};
