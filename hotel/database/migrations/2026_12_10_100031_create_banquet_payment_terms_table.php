<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banquet Payment Term (child rows of Venue Booking).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/banquet_payment_term.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banquet_payment_terms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('venue_booking_id')->constrained('venue_bookings')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->string('milestone');
            $table->date('due_date')->nullable();
            $table->decimal('percent', 9, 4)->nullable();
            $table->decimal('amount', 18, 2)->nullable();
            $table->string('status', 140)->nullable()->default('Pending')->comment('one of: Pending | Overdue | Received | Waived');
            $table->date('received_on')->nullable();
            $table->string('reference')->nullable();
            $table->string('payment_link_id')->nullable();
            $table->string('payment_link_url')->nullable();
            $table->date('guest_reminded_on')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banquet_payment_terms');
    }
};
