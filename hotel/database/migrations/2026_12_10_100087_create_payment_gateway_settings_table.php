<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payment Gateway Settings (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/payment_gateway_settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_gateway_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('gateway', 140)->nullable()->default('Razorpay')->comment('one of: Razorpay | Cashfree');
            $table->boolean('enabled')->default(true);
            $table->boolean('test_mode')->default(false);
            $table->string('key_id')->nullable();
            $table->text('key_secret')->nullable()->comment('secret: store with the \'encrypted\' cast');
            $table->text('webhook_secret')->nullable()->comment('secret: store with the \'encrypted\' cast');
            $table->timestamps();
            $table->unique(['property_id']);  // Kamra names it PGW-{property}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_gateway_settings');
    }
};
