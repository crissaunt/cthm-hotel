<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banquet Function Item (child rows of Venue Booking).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/banquet_function_item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banquet_function_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('venue_booking_id')->constrained('venue_bookings')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->string('item_type', 140)->default('Other')->comment('one of: Venue Rental | Menu | Food & Beverage | Alcohol | Audio Visual | Decor | Entertainment | Furniture & Setup | Staffing | Accommodation | Stationery | Other');
            $table->string('item_name');
            $table->foreignId('banquet_menu_id')->nullable()->constrained('banquet_menus')->nullOnDelete();
            $table->foreignId('service_item_id')->nullable()->constrained('banquet_service_items')->nullOnDelete();
            $table->text('description')->nullable();
            $table->decimal('qty', 18, 6)->nullable()->default(1);
            $table->decimal('actual_qty', 18, 6)->nullable();
            $table->string('uom', 140)->nullable()->default('Lot')->comment('one of: Pax | Hour | Day | Unit | Lot');
            $table->decimal('list_rate', 18, 2)->nullable();
            $table->decimal('rate', 18, 2)->nullable();
            $table->decimal('cost_rate', 18, 2)->nullable();
            $table->boolean('chargeable')->default(true);
            $table->boolean('is_alcohol')->default(false);
            $table->boolean('on_pack_list')->default(false);
            $table->decimal('amount', 18, 2)->nullable();
            $table->decimal('net_amount', 18, 2)->nullable();
            $table->boolean('rates_include_tax')->default(false);
            $table->boolean('tax_exempt')->default(false);
            $table->decimal('gst_rate', 9, 4)->nullable();
            $table->decimal('gst_amount', 18, 2)->nullable();
            $table->decimal('total', 18, 2)->nullable();
            $table->decimal('cost_amount', 18, 2)->nullable();
            $table->decimal('input_tax', 18, 2)->nullable();
            $table->string('notes')->nullable();
            $table->boolean('is_supplementary')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banquet_function_items');
    }
};
