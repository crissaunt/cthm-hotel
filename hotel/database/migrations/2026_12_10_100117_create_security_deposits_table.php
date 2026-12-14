<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Security Deposit (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/security_deposit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_deposits', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:DEP-{#####}');
            $table->foreignId('reservation_id')->constrained('reservations');
            $table->foreignId('property_id')->nullable()->constrained('properties')->nullOnDelete();
            $table->foreignId('guest_id')->nullable()->constrained('guests')->nullOnDelete();
            $table->string('status', 140)->default('Required')->comment('one of: Required | Waived | Collected | Held | Withheld | Refunded');
            $table->string('method', 140)->nullable()->default('payment')->comment('one of: payment | cash | authorization | waiver');
            $table->decimal('required_amount', 18, 2);
            $table->decimal('collected_amount', 18, 2)->nullable()->default(0);
            $table->decimal('withheld_amount', 18, 2)->nullable()->default(0);
            $table->decimal('refunded_amount', 18, 2)->nullable()->default(0);
            $table->decimal('balance', 18, 2)->nullable()->default(0);
            $table->text('reason')->nullable();
            $table->string('evidence')->nullable();
            $table->string('refund_reference')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_deposits');
    }
};
