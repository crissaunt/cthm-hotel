<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Room Block (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/room_block.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('room_id')->constrained('rooms');
            $table->string('reason', 140)->default('House Use')->comment('one of: House Use | VIP Hold | Owner | Maintenance | Other');
            $table->date('from_date');
            $table->date('to_date');
            $table->string('block_status', 140)->nullable()->default('Active')->comment('one of: Active | Released');
            $table->text('note')->nullable();
            $table->foreignId('released_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('released_on')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_blocks');
    }
};
