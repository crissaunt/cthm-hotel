<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ingredient Ledger Entry (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/ingredient_ledger_entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ingredient_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:SLE-{YYYY}-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('outlet_id')->constrained('pos_outlets');
            $table->foreignId('ingredient_id')->constrained('ingredients');
            $table->decimal('qty_change', 18, 6)->nullable();
            $table->decimal('balance_after', 18, 6)->nullable();
            $table->dateTime('posted_at')->nullable();
            $table->decimal('counted_qty', 18, 6)->nullable();
            $table->string('reason', 140)->comment('one of: Opening | Received | Consumed | Wastage | Count | Return | Production');
            $table->string('reference_doctype', 140)->nullable()->comment('DocType name');
            $table->string('reference_name')->nullable();
            $table->text('note')->nullable();
            $table->string('supplier')->nullable();
            $table->string('invoice_no')->nullable();
            $table->string('batch_id')->nullable();
            $table->decimal('cost_per_unit', 18, 2)->nullable();
            $table->decimal('purchase_qty', 18, 6)->nullable();
            $table->string('purchase_uom')->nullable();
            $table->decimal('purchase_size', 18, 6)->nullable();
            $table->decimal('purchase_price', 18, 2)->nullable();
            $table->string('price_entry', 140)->nullable()->comment('one of: Entered | Not entered');
            $table->decimal('cost_before', 18, 2)->nullable();
            $table->decimal('cost_after', 18, 2)->nullable();
            $table->boolean('cancelled')->default(false);
            $table->foreignId('cancelled_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->decimal('original_qty_change', 18, 6)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ingredient_ledger_entries');
    }
};
