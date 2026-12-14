<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Controls for the folio ledger (folio_charges and folio_payments) and a separate ledger for security deposits.
     *
     * Sign convention, the same in every ledger table: an amount is signed by its effect. On folio_charges a positive
     * total is owed by the guest and a negative one (a void, reversal or adjustment) takes it back. On folio_payments a
     * positive amount is money received and a negative one (a refund, void or reversal) is money given back or undone.
     * On security_deposit_transactions a positive amount adds to what the hotel holds and a negative one takes it out.
     * Code never flips a sign by kind: the sign is set once, when the row is written. Charge rows written before this
     * migration that mark their correction with reversal_of, and discount-type charges, may still be negative.
     *
     * Existing rows are not changed. Old "Security Deposit" folio payments are reconciled by hand with
     * `php artisan folios:reconcile-deposits`, which only reports until it is told to apply a row.
     */
    public function up(): void
    {
        Schema::table('transaction_codes', function (Blueprint $table) {
            $table->boolean('tax_inclusive')->default(false)->comment('true when an amount entered for this code already includes its tax');
        });

        Schema::table('folio_charges', function (Blueprint $table) {
            $table->boolean('tax_inclusive')->default(false)->comment('how the entered amount was read when the tax was worked out');
            $table->string('entry_kind', 20)->default('Charge')->comment('one of: Charge | Void | Reversal | Adjustment');
            $table->foreignId('reverses_charge_id')->nullable()->unique()->constrained('folio_charges')->restrictOnDelete();
            $table->foreignId('adjusts_charge_id')->nullable()->constrained('folio_charges')->restrictOnDelete();
            $table->dateTime('voided_at')->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('posted_by_id')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('folio_payments', function (Blueprint $table) {
            $table->foreignId('reverses_payment_id')->nullable()->unique()->constrained('folio_payments')->restrictOnDelete();
            $table->dateTime('voided_at')->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('recorded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('security_deposit_transaction_id')->nullable()->unique();
            $table->dateTime('reclassified_at')->nullable()->comment('a legacy Security Deposit payment moved to the deposit ledger');
            $table->foreignId('reclassified_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unique(['folio_id', 'idempotency_key'], 'folio_payments_folio_idempotency_unique');
        });

        Schema::table('security_deposits', function (Blueprint $table) {
            $table->unique('reservation_id');
        });

        Schema::create('security_deposit_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('security_deposit_id')->constrained('security_deposits')->restrictOnDelete();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('kind', 20)->comment('one of: Collect | Refund | Apply | Withhold | Reversal');
            $table->decimal('amount', 18, 2)->comment('signed: positive adds to the deposit held, negative takes it out');
            $table->date('posting_date');
            $table->string('mode', 140)->nullable();
            $table->string('reference')->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('folio_payment_id')->nullable()->unique()->constrained('folio_payments')->restrictOnDelete();
            $table->foreignId('folio_charge_id')->nullable()->unique()->constrained('folio_charges')->restrictOnDelete();
            $table->foreignId('reverses_transaction_id')->nullable()->unique()->constrained('security_deposit_transactions')->restrictOnDelete();
            $table->foreignId('legacy_folio_payment_id')->nullable()->unique()->constrained('folio_payments')->restrictOnDelete();
            $table->string('idempotency_key')->nullable();
            $table->foreignId('recorded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['security_deposit_id', 'idempotency_key'], 'deposit_txn_idempotency_unique');
            $table->index(['security_deposit_id', 'id']);
        });

        Schema::table('folio_payments', function (Blueprint $table) {
            $table->foreign('security_deposit_transaction_id')->references('id')->on('security_deposit_transactions')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'pgsql') {
            // NOT VALID: the rule holds for every new row; rows written before the ledger existed are left as they were.
            DB::statement("ALTER TABLE folio_payments ADD CONSTRAINT folio_payments_sign_by_kind CHECK (
                (payment_kind IN ('Payment', 'Advance', 'Deposit Applied', 'Security Deposit') AND amount > 0)
                OR (payment_kind = 'Refund' AND amount < 0)
                OR (payment_kind IN ('Void', 'Reversal') AND amount <> 0)
            ) NOT VALID");
            DB::statement("ALTER TABLE folio_charges ADD CONSTRAINT folio_charges_sign_by_kind CHECK (
                (entry_kind = 'Charge' AND (total >= 0 OR reversal_of IS NOT NULL OR charge_type IN ('Discount', 'Allowance', 'Rate Adjustment'))) OR (entry_kind IN ('Void', 'Reversal', 'Adjustment') AND total < 0)
            ) NOT VALID");
            DB::statement("ALTER TABLE security_deposit_transactions ADD CONSTRAINT deposit_txn_sign_by_kind CHECK (
                (kind = 'Collect' AND amount > 0) OR (kind IN ('Refund', 'Apply', 'Withhold') AND amount < 0) OR (kind = 'Reversal' AND amount <> 0)
            )");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE folio_payments DROP CONSTRAINT IF EXISTS folio_payments_sign_by_kind');
            DB::statement('ALTER TABLE folio_charges DROP CONSTRAINT IF EXISTS folio_charges_sign_by_kind');
        }

        Schema::table('folio_payments', function (Blueprint $table) {
            $table->dropForeign(['security_deposit_transaction_id']);
        });

        Schema::dropIfExists('security_deposit_transactions');

        Schema::table('security_deposits', fn (Blueprint $table) => $table->dropUnique(['reservation_id']));

        Schema::table('folio_payments', function (Blueprint $table) {
            $table->dropUnique('folio_payments_folio_idempotency_unique');
            $table->dropConstrainedForeignId('reverses_payment_id');
            $table->dropConstrainedForeignId('recorded_by_id');
            $table->dropConstrainedForeignId('reclassified_by_id');
            $table->dropUnique(['security_deposit_transaction_id']);
            $table->dropColumn(['voided_at', 'reason', 'security_deposit_transaction_id', 'reclassified_at']);
        });

        Schema::table('folio_charges', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reverses_charge_id');
            $table->dropConstrainedForeignId('adjusts_charge_id');
            $table->dropConstrainedForeignId('posted_by_id');
            $table->dropColumn(['tax_inclusive', 'entry_kind', 'voided_at', 'reason']);
        });

        Schema::table('transaction_codes', fn (Blueprint $table) => $table->dropColumn('tax_inclusive'));
    }
};
