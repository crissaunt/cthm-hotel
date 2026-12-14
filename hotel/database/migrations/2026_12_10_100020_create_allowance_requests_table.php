<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Allowance Request (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/allowance_request.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('allowance_requests', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: ALW-.#####');
            $table->string('serial')->nullable()->unique();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('folio_id')->constrained('folios');
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $table->string('kind', 140)->nullable()->default('Allowance')->comment('one of: Allowance | Write Off');
            $table->foreignId('city_ledger_account_id')->nullable()->constrained('city_ledger_accounts')->nullOnDelete();
            $table->decimal('amount', 18, 2);
            $table->decimal('gst_rate', 9, 4)->nullable();
            $table->foreignId('reason_code_id')->nullable()->constrained('reason_codes')->nullOnDelete();
            $table->text('reason');
            $table->string('status', 140)->nullable()->default('Pending')->comment('one of: Pending | Approved | Rejected');
            $table->foreignId('requested_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('requested_on')->nullable();
            $table->string('channel')->nullable();
            $table->foreignId('decided_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('decided_on')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('allowance_requests');
    }
};
