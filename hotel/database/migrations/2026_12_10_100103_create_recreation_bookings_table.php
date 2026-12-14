<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recreation Booking (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/recreation_booking.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recreation_bookings', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:RB-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('facility_id')->constrained('recreation_facilities');
            $table->string('facility_name')->nullable();
            $table->foreignId('treatment_id')->nullable()->constrained('recreation_treatments')->nullOnDelete();
            $table->foreignId('therapist_id')->nullable()->constrained('recreation_therapists')->nullOnDelete();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('recreation_customers')->nullOnDelete();
            $table->string('who')->nullable();
            $table->string('status', 140)->nullable()->default('Booked')->comment('one of: Booked | Arrived | Cancelled | No Show');
            $table->decimal('price', 18, 2)->nullable();
            $table->foreignId('visit_id')->nullable()->constrained('recreation_visits')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recreation_bookings');
    }
};
