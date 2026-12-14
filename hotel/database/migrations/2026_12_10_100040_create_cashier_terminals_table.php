<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cashier Terminal (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/cashier_terminal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_terminals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('terminal_name');
            $table->string('kind', 140)->nullable()->default('Front Desk')->comment('one of: Front Desk | Restaurant | Bar | Spa | Cash Office | Other');
            $table->foreignId('outlet_id')->nullable()->constrained('pos_outlets')->nullOnDelete();
            $table->decimal('default_float', 18, 2)->nullable();
            $table->boolean('disabled')->default(false);
            $table->foreignId('bill_printer_id')->nullable()->constrained('kitchen_printers')->nullOnDelete();
            $table->timestamps();
            $table->unique(['property_id', 'terminal_name']);  // Kamra names it {property}-{terminal_name}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_terminals');
    }
};
