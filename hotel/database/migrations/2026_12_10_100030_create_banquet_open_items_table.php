<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banquet Open Item (child rows of Venue Booking).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/banquet_open_item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banquet_open_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('venue_booking_id')->constrained('venue_bookings')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->string('title');
            $table->text('detail')->nullable();
            $table->string('owner_side', 140)->nullable()->default('Hotel')->comment('one of: Hotel | Client');
            $table->date('due_date')->nullable();
            $table->decimal('price_impact', 18, 2)->nullable();
            $table->string('status', 140)->nullable()->default('Open')->comment('one of: Open | Agreed | Dropped');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banquet_open_items');
    }
};
