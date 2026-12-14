<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Print Job (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/print_job.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('printer_id')->constrained('kitchen_printers');
            $table->string('kind', 140)->nullable()->default('KOT')->comment('one of: KOT | Void | Reprint | Test | Bill');
            $table->string('status', 140)->nullable()->default('Queued')->comment('one of: Queued | Printing | Printed | Failed');
            $table->foreignId('pos_order_id')->nullable()->constrained('pos_orders')->nullOnDelete();
            $table->foreignId('outlet_id')->nullable()->constrained('pos_outlets')->nullOnDelete();
            $table->integer('kot_no')->nullable();
            $table->integer('attempts')->nullable()->default(0);
            $table->dateTime('claimed_at')->nullable();
            $table->dateTime('printed_at')->nullable();
            $table->text('error')->nullable();
            $table->longText('payload')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_jobs');
    }
};
