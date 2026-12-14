<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Night Audit Log (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/night_audit_log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('night_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->date('business_date')->nullable();
            $table->string('status', 140)->nullable()->comment('one of: Closed | Held | Skipped | Failed');
            $table->string('run_trigger', 140)->nullable()->comment('one of: Scheduled | Manual');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->foreignId('audit_id')->nullable()->constrained('night_audit_runs')->nullOnDelete();
            $table->text('message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('night_audit_logs');
    }
};
