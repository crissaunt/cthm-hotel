<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Printer (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/kitchen_printer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kitchen_printers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('printer_name');
            $table->string('connection', 140)->nullable()->default('Print station')->comment('one of: Print station | Direct IP');
            $table->string('paper_width', 140)->nullable()->default('80 mm')->comment('one of: 80 mm | 58 mm');
            $table->integer('copies')->nullable()->default(1);
            $table->string('ip_address')->nullable();
            $table->integer('port')->nullable()->default(9100);
            $table->foreignId('fallback_printer_id')->nullable()->constrained('kitchen_printers')->nullOnDelete();
            $table->boolean('disabled')->default(false);
            $table->dateTime('last_seen')->nullable();
            $table->dateTime('last_printed')->nullable();
            $table->text('last_error')->nullable();
            $table->boolean('prints_kots')->default(true);
            $table->boolean('prints_bills')->default(false);
            $table->timestamps();
            $table->unique(['property_id', 'printer_name']);  // Kamra names it {property}-{printer_name}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kitchen_printers');
    }
};
