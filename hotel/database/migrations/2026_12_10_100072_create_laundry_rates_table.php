<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laundry Rate (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/laundry_rate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laundry_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('item_name');
            $table->string('service_type', 140)->comment('one of: Wash & Iron | Dry Clean | Iron Only');
            $table->decimal('rate', 18, 2);
            $table->decimal('express_rate', 18, 2)->nullable();
            $table->boolean('disabled')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laundry_rates');
    }
};
