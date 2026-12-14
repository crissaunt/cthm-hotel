<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reason Code (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/reason_code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reason_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('description');
            $table->string('category', 140)->comment('one of: Void | Adjust | Rate Change | Refund | Paid Out | NC | Payment Reversal | POS Refund');
            $table->boolean('requires_supervisor')->default(false);
            $table->boolean('disabled')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reason_codes');
    }
};
