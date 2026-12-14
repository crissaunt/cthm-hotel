<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exchange Rate (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/exchange_rate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('currency');
            $table->date('rate_date');
            $table->decimal('buy_rate', 18, 6);
            $table->decimal('sell_rate', 18, 6);
            $table->decimal('service_tax_pct', 9, 4)->nullable()->default(0);
            $table->decimal('max_exchange', 18, 2)->nullable();
            $table->boolean('disabled')->default(false);
            $table->string('source', 140)->nullable()->default('Manual')->comment('one of: Manual | Online');
            $table->foreignId('set_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('market_rate', 18, 6)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
