<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recreation Visit (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/recreation_visit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recreation_visits', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:RV-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('facility_id')->constrained('recreation_facilities');
            $table->string('facility_name')->nullable();
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $table->foreignId('guest_id')->nullable()->constrained('guests')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('recreation_customers')->nullOnDelete();
            $table->foreignId('membership_id')->nullable()->constrained('recreation_memberships')->nullOnDelete();
            $table->unsignedBigInteger('booking_id')->nullable()->index();
            $table->string('who');
            $table->string('status', 140)->default('In')->comment('one of: In | Out');
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->string('payment_mode', 140)->comment('one of: Folio | Cash | Membership | Complimentary');
            $table->decimal('amount', 18, 2)->nullable()->default(0);
            $table->string('paid_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recreation_visits');
    }
};
