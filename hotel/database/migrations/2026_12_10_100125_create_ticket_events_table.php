<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ticket Event (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/ticket_event.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('service_tickets');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('kind', 140)->comment('one of: Created | Assigned | Status | Priority | Note | Reopened');
            $table->foreignId('by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('at')->nullable();
            $table->string('from_value')->nullable();
            $table->string('to_value')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_events');
    }
};
