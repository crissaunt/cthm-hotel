<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banquet Service Item (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/banquet_service_item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banquet_service_items', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:BSVC-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('item_name');
            $table->string('category', 140)->nullable()->default('Audio Visual')->comment('one of: Audio Visual | Decor | Entertainment | Furniture & Setup | Staffing | Beverage | Alcohol | Accommodation | Stationery | Other');
            $table->string('uom', 140)->nullable()->default('Per Event')->comment('one of: Per Event | Per Hour | Per Day | Per Pax | Per Unit');
            $table->integer('stock_qty')->nullable();
            $table->decimal('rate', 18, 2)->nullable();
            $table->decimal('cost_rate', 18, 2)->nullable();
            $table->decimal('cost_gst_rate', 9, 4)->nullable()->default(18);
            $table->decimal('gst_rate', 9, 4)->nullable()->default(18);
            $table->boolean('rates_include_tax')->default(false);
            $table->boolean('chargeable')->default(true);
            $table->boolean('is_alcohol')->default(false);
            $table->boolean('on_pack_list')->default(true);
            $table->text('description')->nullable();
            $table->boolean('disabled')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banquet_service_items');
    }
};
