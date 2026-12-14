<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Group Room Block (child rows of Group Booking).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/group_room_block.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('group_room_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_booking_id')->constrained('group_bookings')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->foreignId('room_type_id')->constrained('room_types');
            $table->integer('rooms_blocked');
            $table->integer('rooms_released')->nullable();
            $table->decimal('block_rate', 18, 2)->nullable();
            $table->text('nightly_counts')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_room_blocks');
    }
};
