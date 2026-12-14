<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Group Booking (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/group_booking.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('group_bookings', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:GRP-{YYYY}-{####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('group_name');
            $table->foreignId('company_id')->nullable()->constrained('corporate_accounts')->nullOnDelete();
            $table->string('group_type', 140)->nullable()->comment('one of: Corporate | Wedding | Event | Tour | Other');
            $table->foreignId('master_reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $table->string('master_pays', 140)->nullable()->default('Nothing (guest pays unless rules say so)')->comment('one of: Room only | Room and F&B (liquor to guest) | Everything except liquor | Nothing (guest pays unless rules say so)');
            $table->date('check_in_date');
            $table->date('check_out_date');
            $table->string('status', 140)->nullable()->default('Open')->comment('one of: Open | Confirmed | Cancelled');
            $table->text('notes')->nullable();
            $table->date('cutoff_date')->nullable();
            $table->decimal('attrition_pct', 9, 4)->nullable();
            $table->decimal('deposit_due', 18, 2)->nullable();
            $table->dateTime('released_on')->nullable();
            $table->foreignId('event_id')->nullable()->constrained('venue_bookings')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_bookings');
    }
};
