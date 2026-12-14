<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS Table Reservation (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/pos_table_reservation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_table_reservations', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:TRES-{YYYY}-{#####}');
            $table->foreignId('property_id')->nullable()->constrained('properties')->nullOnDelete();
            $table->foreignId('outlet_id')->constrained('pos_outlets');
            $table->string('table_no');
            $table->dateTime('reserved_at');
            $table->string('status', 140)->nullable()->default('Booked')->comment('one of: Booked | Seated | Cancelled | No Show');
            $table->string('guest_name');
            $table->string('phone')->nullable();
            $table->integer('party_size')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_table_reservations');
    }
};
