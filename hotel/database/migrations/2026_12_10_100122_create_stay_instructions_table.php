<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stay Instruction (child rows of Reservation).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/stay_instruction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stay_instructions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->constrained('reservations')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->string('department', 140)->comment('one of: Front Desk | Housekeeping | F&B | Concierge | Transport | Maintenance | Security');
            $table->text('instruction');
            $table->string('status', 140)->nullable()->default('Open')->comment('one of: Open | Done');
            $table->foreignId('done_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('done_on')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stay_instructions');
    }
};
