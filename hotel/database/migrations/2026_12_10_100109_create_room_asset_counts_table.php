<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Room Asset Count (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/room_asset_count.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_asset_counts', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: RAC-.#####');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('room_id')->constrained('rooms');
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $table->foreignId('housekeeping_task_id')->nullable()->constrained('housekeeping_tasks')->nullOnDelete();
            $table->string('status', 140)->nullable()->comment('one of: All present | Items missing | Settled');
            $table->foreignId('counted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('counted_on')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_asset_counts');
    }
};
