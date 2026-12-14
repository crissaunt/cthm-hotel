<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Itinerary (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/itinerary.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('itineraries', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:ITN-{YYYY}-{#####}');
            $table->foreignId('guest_id')->constrained('guests');
            $table->string('guest_name')->nullable()->comment('copied from guest.full_name');
            $table->foreignId('company_id')->nullable()->constrained('corporate_accounts')->nullOnDelete();
            $table->foreignId('travel_agent_id')->nullable()->constrained('travel_agents')->nullOnDelete();
            $table->string('booked_by_name')->nullable();
            $table->string('booked_by_phone')->nullable();
            $table->string('idempotency_key')->nullable()->unique();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('itineraries');
    }
};
