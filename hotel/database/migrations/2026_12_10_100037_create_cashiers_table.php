<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cashier (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/cashier.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashiers', function (Blueprint $table) {
            $table->id();
            $table->string('cashier_id')->unique();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('property_id')->constrained('properties');
            $table->boolean('is_floating')->default(false);
            $table->boolean('disabled')->default(false);
            $table->decimal('max_cash_refund', 18, 2)->nullable()->default(5000);
            $table->text('allowed_modes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cashiers');
    }
};
