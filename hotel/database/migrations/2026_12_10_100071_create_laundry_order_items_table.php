<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laundry Order Item (child rows of Laundry Order).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/laundry_order_item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laundry_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('laundry_order_id')->constrained('laundry_orders')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->string('item_name');
            $table->string('service_type', 140)->nullable()->comment('one of: Wash & Iron | Dry Clean | Iron Only');
            $table->integer('qty')->nullable();
            $table->integer('returned_qty')->nullable();
            $table->decimal('rate', 18, 2)->nullable();
            $table->decimal('amount', 18, 2)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laundry_order_items');
    }
};
