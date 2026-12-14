<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS Order Item (child rows of POS Order).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/pos_order_item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pos_order_id')->constrained('pos_orders')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->foreignId('menu_item_id')->constrained('menu_items');
            $table->string('item_name')->nullable()->comment('copied from menu_item.item_name');
            $table->decimal('qty', 18, 6)->nullable()->default(1);
            $table->decimal('rate', 18, 2)->nullable()->comment('copied from menu_item.price');
            $table->decimal('menu_rate', 18, 2)->nullable();
            $table->decimal('amount', 18, 2)->nullable();
            $table->string('instructions')->nullable();
            $table->longText('modifiers')->nullable();
            $table->decimal('modifier_total', 18, 2)->nullable();
            $table->string('kot_status', 140)->nullable()->default('New')->comment('one of: New | Fired | Prepared');
            $table->dateTime('fired_at')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('prepared_at')->nullable();
            $table->dateTime('picked_up_at')->nullable();
            $table->boolean('stock_posted')->default(false);
            $table->string('stock_item')->nullable();
            $table->boolean('voided')->default(false);
            $table->string('void_reason')->nullable();
            $table->boolean('void_seen')->default(false);
            $table->foreignId('voided_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('void_approved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_order_items');
    }
};
