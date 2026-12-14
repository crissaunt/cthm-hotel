<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cashier Session (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/cashier_session.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('cashier_id')->constrained('cashiers');
            $table->foreignId('user_id')->constrained('users');
            $table->date('business_date');
            $table->string('terminal')->nullable();
            $table->string('status', 140)->default('Open')->comment('one of: Open | Closed');
            $table->decimal('opening_float', 18, 2)->nullable()->default(0);
            $table->decimal('system_cash', 18, 2)->nullable()->default(0);
            $table->decimal('system_card', 18, 2)->nullable()->default(0);
            $table->decimal('system_upi', 18, 2)->nullable()->default(0);
            $table->decimal('system_other', 18, 2)->nullable()->default(0);
            $table->decimal('paid_outs', 18, 2)->nullable()->default(0);
            $table->decimal('drops', 18, 2)->nullable()->default(0);
            $table->decimal('petty_cash', 18, 2)->nullable()->default(0);
            $table->decimal('expected_cash', 18, 2)->nullable()->default(0);
            $table->decimal('counted_cash', 18, 2)->nullable();
            $table->decimal('variance', 18, 2)->nullable();
            $table->dateTime('opened_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->foreignId('closed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('close_notes')->nullable();
            $table->foreignId('cashier_terminal_id')->nullable()->constrained('cashier_terminals')->nullOnDelete();
            $table->foreignId('outlet_id')->nullable()->constrained('pos_outlets')->nullOnDelete();
            $table->string('variance_status', 140)->nullable()->comment('one of: Needs Review | Approved');
            $table->foreignId('variance_approved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('cash_count')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_sessions');
    }
};
