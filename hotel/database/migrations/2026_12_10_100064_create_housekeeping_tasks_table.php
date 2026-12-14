<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Housekeeping Task (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/housekeeping_task.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('housekeeping_tasks', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:HK-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('room_id')->constrained('rooms');
            $table->string('task_type', 140)->nullable()->default('Checkout Clean')->comment('one of: Checkout Clean | Stayover Clean | Deep Clean | Inspection | Maintenance');
            $table->string('priority', 140)->nullable()->default('Medium')->comment('one of: Low | Medium | High | Urgent');
            $table->string('status', 140)->nullable()->default('Pending')->comment('one of: Pending | In Progress | Done | Verified');
            $table->foreignId('assigned_to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('assignment_status', 140)->nullable()->default('Unassigned')->comment('one of: Unassigned | Assigned | Accepted');
            $table->dateTime('due_by')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $table->text('reject_reason')->nullable();
            $table->boolean('breached')->default(false);
            $table->integer('escalation_level')->nullable()->default(0);
            $table->dateTime('completed_on')->nullable();
            $table->foreignId('clean_task_id')->nullable()->constrained('housekeeping_tasks')->nullOnDelete();
            $table->string('inspection_result', 140)->nullable()->comment('one of: Passed | Failed');
            $table->text('fail_reason')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('housekeeping_tasks');
    }
};
