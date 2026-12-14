<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Company Payment Request (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/company_payment_request.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_payment_requests', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: CLP-.#####');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('account_id')->constrained('city_ledger_accounts');
            $table->string('company')->nullable();
            $table->decimal('amount', 18, 2);
            $table->string('mode')->nullable();
            $table->string('reference')->nullable();
            $table->date('received_on')->nullable();
            $table->longText('allocations')->nullable();
            $table->longText('withholdings')->nullable();
            $table->string('idempotency_key')->nullable();
            $table->string('status', 140)->nullable()->default('Pending')->comment('one of: Pending | Confirmed | Rejected');
            $table->foreignId('requested_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('requested_on')->nullable();
            $table->string('channel')->nullable();
            $table->foreignId('decided_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('decided_on')->nullable();
            $table->text('decision_note')->nullable();
            $table->foreignId('payment_id')->nullable()->constrained('city_ledger_entries')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_payment_requests');
    }
};
