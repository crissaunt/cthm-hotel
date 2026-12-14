<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cash Transfer (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/cash_transfer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_transfers', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:CT-{####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('kind', 140)->default('Drop')->comment('one of: Drop | Bank Deposit');
            $table->string('status', 140)->nullable()->default('Pending')->comment('one of: Pending | Received | Rejected');
            $table->decimal('amount', 18, 2);
            $table->date('business_date')->nullable();
            $table->foreignId('from_session_id')->nullable()->constrained('cashier_sessions')->nullOnDelete();
            $table->foreignId('from_terminal_id')->nullable()->constrained('cashier_terminals')->nullOnDelete();
            $table->foreignId('to_terminal_id')->nullable()->constrained('cashier_terminals')->nullOnDelete();
            $table->foreignId('requested_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('requested_at')->nullable();
            $table->foreignId('received_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('received_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_transfers');
    }
};
