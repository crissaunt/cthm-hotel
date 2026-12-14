<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vendor (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/vendor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('vendor_name');
            $table->string('expense_category', 140)->nullable()->default('Other')->comment('one of: Food & Beverage Supplies | Linen & Laundry | Housekeeping Supplies | Utilities | Repairs & Maintenance | Staff Costs | Rent & Leases | Commissions & Marketing | Professional Fees | Other');
            $table->integer('payment_terms_days')->nullable()->default(30);
            $table->string('tax_id')->nullable();
            $table->string('contact_name')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('disabled')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendors');
    }
};
