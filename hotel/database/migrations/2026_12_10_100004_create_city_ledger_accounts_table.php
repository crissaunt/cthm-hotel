<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * City Ledger Account (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/city_ledger_account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('city_ledger_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('company_id')->constrained('corporate_accounts');
            $table->string('account_number')->nullable();
            $table->text('billing_address')->nullable();
            $table->decimal('credit_limit', 18, 2)->nullable()->default(0);
            $table->boolean('use_default_credit_days')->default(true);
            $table->integer('credit_days')->nullable()->default(0);
            $table->decimal('balance', 18, 2)->nullable()->default(0);
            $table->boolean('disabled')->default(false);
            $table->boolean('restricted')->default(false);
            $table->string('restricted_reason')->nullable();
            $table->string('idempotency_key')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('city_ledger_accounts');
    }
};
