<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Room Asset Count Line (child rows of Room Asset Count).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/room_asset_count_line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_asset_count_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_asset_count_id')->constrained('room_asset_counts')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->foreignId('item_id')->constrained('room_asset_items');
            $table->string('item_name')->nullable();
            $table->string('group_name')->nullable();
            $table->integer('expected')->nullable();
            $table->integer('counted')->nullable();
            $table->integer('short')->nullable();
            $table->string('decision', 140)->nullable()->comment('one of: Charged | Not charged');
            $table->boolean('confirmed')->default(false);
            $table->decimal('amount', 18, 2)->nullable();
            $table->foreignId('decided_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('decided_on')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_asset_count_lines');
    }
};
