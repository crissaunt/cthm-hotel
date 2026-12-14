<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banquet Quote Revision (child rows of Venue Booking).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/banquet_quote_revision.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banquet_quote_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('venue_booking_id')->constrained('venue_bookings')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->integer('version')->nullable();
            $table->dateTime('revised_on')->nullable();
            $table->foreignId('revised_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('grand_total', 18, 2)->nullable();
            $table->integer('pax')->nullable();
            $table->text('change_note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banquet_quote_revisions');
    }
};
