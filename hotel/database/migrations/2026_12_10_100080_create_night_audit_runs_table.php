<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Night Audit Run (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/night_audit_run.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('night_audit_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->date('business_date');
            $table->string('status', 140)->nullable()->default('Completed')->comment('one of: Completed | Completed with Warnings | Draft');
            $table->integer('room_charges_posted')->nullable();
            $table->decimal('amount_posted', 18, 2)->nullable();
            $table->integer('no_shows_flagged')->nullable();
            $table->integer('late_arrivals_held')->nullable();
            $table->integer('no_show_fees_waived')->nullable();
            $table->integer('folios_opened')->nullable();
            $table->string('run_trigger', 140)->nullable()->default('Manual')->comment('one of: Manual | Scheduled | System');
            $table->foreignId('run_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->integer('exceptions')->nullable();
            $table->longText('acknowledgements')->nullable();
            $table->longText('auditor_notes')->nullable();
            $table->integer('eod_step')->nullable()->default(1);
            $table->longText('eod_state')->nullable();
            $table->text('log')->nullable();
            $table->longText('report_pack')->nullable();
            $table->timestamps();
            $table->unique(['business_date', 'property_id']);  // Kamra names it AUDIT-{business_date}-{property}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('night_audit_runs');
    }
};
