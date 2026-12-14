<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Room Discrepancy (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/room_discrepancy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_discrepancies', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: RSD-.#####');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('room_id')->constrained('rooms');
            $table->string('issue');
            $table->string('front_office')->nullable();
            $table->string('housekeeping')->nullable();
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $table->string('status', 140)->nullable()->default('Open')->comment('one of: Open | Closed');
            $table->foreignId('case_owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('opened_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('opened_on')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('closed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('closed_on')->nullable();
            $table->text('close_reason')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_discrepancies');
    }
};
