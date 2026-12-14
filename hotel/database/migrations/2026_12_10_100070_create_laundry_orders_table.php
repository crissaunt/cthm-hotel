<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laundry Order (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/laundry_order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laundry_orders', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:LND-{YYYY}-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('order_type', 140)->nullable()->default('Guest')->comment('one of: Guest | House');
            $table->foreignId('room_id')->nullable()->constrained('rooms')->nullOnDelete();
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $table->string('guest_name')->nullable();
            $table->string('house_label')->nullable();
            $table->string('status', 140)->nullable()->default('Requested')->comment('one of: Requested | Collected | In Process | Ready | Delivered | Cancelled');
            $table->boolean('express')->default(false);
            $table->boolean('complimentary')->default(false);
            $table->text('notes')->nullable();
            $table->decimal('total', 18, 2)->nullable();
            $table->foreignId('collected_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('collected_at')->nullable();
            $table->dateTime('ready_by')->nullable();
            $table->foreignId('delivered_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('delivered_at')->nullable();
            $table->boolean('posted_to_folio')->default(false);
            $table->text('shortage_note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laundry_orders');
    }
};
