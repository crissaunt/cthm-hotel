<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banquet Function Task (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/banquet_function_task.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banquet_function_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('venue_booking_id')->constrained('venue_bookings');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('department', 140)->comment('one of: Sales | Finance | Housekeeping | F&B | Engineering | HR');
            $table->string('title');
            $table->date('due_date')->nullable();
            $table->string('status', 140)->nullable()->default('Open')->comment('one of: Open | Done');
            $table->dateTime('completed_on')->nullable();
            $table->foreignId('completed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('template_id')->nullable()->constrained('banquet_checklist_templates')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banquet_function_tasks');
    }
};
