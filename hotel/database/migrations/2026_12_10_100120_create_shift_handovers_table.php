<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shift Handover (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/shift_handover.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_handovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('shift', 140)->comment('one of: Morning | Evening | Night');
            $table->date('shift_date');
            $table->string('status', 140)->nullable()->default('Open')->comment('one of: Open | Closed');
            $table->foreignId('handed_over_to_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('opening_cash', 18, 2)->nullable();
            $table->decimal('cash_collected', 18, 2)->nullable();
            $table->decimal('payouts', 18, 2)->nullable();
            $table->decimal('closing_cash', 18, 2)->nullable();
            $table->text('handover_notes')->nullable();
            $table->timestamps();
            $table->unique(['shift_date', 'shift']);  // Kamra names it SHIFT-{shift_date}-{shift}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_handovers');
    }
};
