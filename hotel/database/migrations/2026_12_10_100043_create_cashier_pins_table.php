<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cashier PIN (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/cashier_pin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_pins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->unique();
            $table->text('pin')->comment('secret: store with the \'encrypted\' cast');
            $table->integer('pin_attempts')->nullable()->default(0);
            $table->dateTime('locked_until')->nullable();
            $table->boolean('must_reset')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_pins');
    }
};
