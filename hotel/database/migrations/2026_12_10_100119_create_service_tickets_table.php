<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Service Ticket (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/service_ticket.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_tickets', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:TKT-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('subject');
            $table->string('category', 140)->comment('one of: Housekeeping | Room Service | Maintenance | Front Desk | Concierge | Complaint | Other');
            $table->string('priority', 140)->nullable()->default('Medium')->comment('one of: Low | Medium | High | Urgent');
            $table->string('status', 140)->nullable()->default('Open')->comment('one of: Open | In Progress | Resolved | Closed | Cancelled');
            $table->string('source', 140)->nullable()->default('Manual')->comment('one of: Manual | AI Agent | Voice | WhatsApp | QR');
            $table->foreignId('room_id')->nullable()->constrained('rooms')->nullOnDelete();
            $table->foreignId('linked_to_id')->nullable()->constrained('service_tickets')->nullOnDelete();
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $table->foreignId('guest_id')->nullable()->constrained('guests')->nullOnDelete();
            $table->string('guest_name')->nullable()->comment('copied from guest.full_name');
            $table->foreignId('assigned_to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('description')->nullable();
            $table->dateTime('due_by')->nullable();
            $table->dateTime('resolved_on')->nullable();
            $table->boolean('breached')->default(false);
            $table->text('resolution_note')->nullable();
            $table->foreignId('assigned_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('assigned_at')->nullable();
            $table->dateTime('first_response_at')->nullable();
            $table->foreignId('resolved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->integer('reopened_count')->nullable()->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_tickets');
    }
};
