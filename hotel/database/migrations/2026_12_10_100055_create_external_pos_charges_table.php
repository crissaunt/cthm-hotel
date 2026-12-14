<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * External POS Charge (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/external_pos_charge.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('external_pos_charges', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: prompt');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('ticket_id');
            $table->string('outlet_name')->nullable();
            $table->foreignId('posted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $table->foreignId('room_id')->nullable()->constrained('rooms')->nullOnDelete();
            $table->foreignId('folio_id')->nullable()->constrained('folios')->nullOnDelete();
            $table->string('charge_type')->nullable();
            $table->string('description')->nullable();
            $table->decimal('amount', 18, 2)->nullable();
            $table->boolean('is_alcohol')->default(false);
            $table->decimal('balance_after', 18, 2)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('external_pos_charges');
    }
};
