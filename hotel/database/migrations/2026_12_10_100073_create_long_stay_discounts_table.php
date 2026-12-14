<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Long Stay Discount (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/long_stay_discount.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('long_stay_discounts', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:LOS-{####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('room_type_id')->nullable()->constrained('room_types')->nullOnDelete();
            $table->integer('min_nights');
            $table->decimal('discount_percent', 9, 4);
            $table->boolean('disabled')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('long_stay_discounts');
    }
};
