<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS Outlet (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/pos_outlet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_outlets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('outlet_name');
            $table->string('outlet_type', 140)->nullable()->default('Restaurant')->comment('one of: Restaurant | Room Service | Bar | Spa | Shop | Other');
            $table->decimal('gst_rate', 9, 4)->nullable()->default(5);
            $table->boolean('prices_include_tax')->default(false);
            $table->string('levy_label')->nullable();
            $table->decimal('levy_percent', 9, 4)->nullable()->default(0);
            $table->boolean('levy_taxable')->default(true);
            $table->boolean('prices_include_levy')->default(false);
            $table->boolean('disabled')->default(false);
            $table->string('kot_mode', 140)->nullable()->default('Use F&B setting')->comment('one of: Use F&B setting | Auto-accept and print | Kitchen presses Start');
            $table->string('logo', 2048)->nullable()->comment('file path');
            $table->string('receipt_design', 140)->nullable()->default('Columns')->comment('one of: Columns | Stacked');
            $table->boolean('print_barcode')->default(true);
            $table->text('tables')->nullable();
            $table->timestamps();
            $table->unique(['property_id', 'outlet_name']);  // Kamra names it {property}-{outlet_name}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_outlets');
    }
};
