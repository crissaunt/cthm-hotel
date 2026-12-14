<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ERPNext Sync Log (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/erpnext_sync_log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erpnext_sync_logs', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: Prompt');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('kind', 140)->nullable()->comment('one of: Business Date | Supplier Bill | Supplier Payment');
            $table->string('reference')->nullable();
            $table->string('journal_entry')->nullable();
            $table->string('status', 140)->nullable()->comment('one of: Posted | Reversed');
            $table->decimal('total', 18, 2)->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erpnext_sync_logs');
    }
};
