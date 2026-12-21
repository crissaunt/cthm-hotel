<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lets a company or a travel agent pay for a stay's room: who pays is kept on the folio, and what an account owes
     * is kept in the city ledger, one account per hotel.
     */
    public function up(): void
    {
        Schema::table('travel_agents', function (Blueprint $table) {
            $table->boolean('credit_allowed')->default(false)->comment('true when stays may be billed to this agent');
        });

        Schema::table('city_ledger_accounts', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->change();
            $table->foreignId('travel_agent_id')->nullable()->constrained('travel_agents');
            $table->unique(['property_id', 'company_id']);
            $table->unique(['property_id', 'travel_agent_id']);
        });

        Schema::table('folios', function (Blueprint $table) {
            $table->foreignId('billed_travel_agent_id')->nullable()->constrained('travel_agents')->nullOnDelete();
            $table->string('billing_reference')->nullable()->comment('purchase order or voucher number from the account');
            $table->dateTime('payer_set_at')->nullable()->comment('when staff last chose who pays; null means never chosen');
        });

        $this->paymentKinds("'Payment', 'Advance', 'Deposit Applied', 'Security Deposit', 'Billed to Account'");
    }

    public function down(): void
    {
        $this->paymentKinds("'Payment', 'Advance', 'Deposit Applied', 'Security Deposit'");

        Schema::table('folios', function (Blueprint $table) {
            $table->dropConstrainedForeignId('billed_travel_agent_id');
            $table->dropColumn(['billing_reference', 'payer_set_at']);
        });

        Schema::table('city_ledger_accounts', function (Blueprint $table) {
            $table->dropUnique(['property_id', 'company_id']);
            $table->dropUnique(['property_id', 'travel_agent_id']);
            $table->dropConstrainedForeignId('travel_agent_id');
        });

        Schema::table('travel_agents', fn (Blueprint $table) => $table->dropColumn('credit_allowed'));
    }

    private function paymentKinds(string $positive): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE folio_payments DROP CONSTRAINT IF EXISTS folio_payments_sign_by_kind');
        DB::statement("ALTER TABLE folio_payments ADD CONSTRAINT folio_payments_sign_by_kind CHECK (
            (payment_kind IN ({$positive}) AND amount > 0)
            OR (payment_kind = 'Refund' AND amount < 0)
            OR (payment_kind IN ('Void', 'Reversal') AND amount <> 0)
        ) NOT VALID");
    }
};
