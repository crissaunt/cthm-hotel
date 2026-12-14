<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS Refund Line (child rows of POS Refund).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/pos_refund_line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_refund_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pos_refund_id')->constrained('pos_refunds')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->string('order_item')->nullable();
            $table->string('item_name')->nullable();
            $table->decimal('qty', 18, 6)->nullable();
            $table->decimal('amount', 18, 2)->nullable();
            $table->boolean('is_beverage')->default(false);
            $table->boolean('back_to_stock')->default(false);
            $table->string('stock_item')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_refund_lines');
    }
};
