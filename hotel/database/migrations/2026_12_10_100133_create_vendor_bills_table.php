<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vendor Bill (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/vendor_bill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_bills', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:VB-{YYYY}-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('vendor_id')->constrained('vendors');
            $table->string('vendor_name')->nullable()->comment('copied from vendor.vendor_name');
            $table->string('bill_number')->nullable();
            $table->date('bill_date');
            $table->date('due_date');
            $table->string('expense_category', 140)->default('Other')->comment('one of: Food & Beverage Supplies | Linen & Laundry | Housekeeping Supplies | Utilities | Repairs & Maintenance | Staff Costs | Rent & Leases | Commissions & Marketing | Professional Fees | Other');
            $table->text('description')->nullable();
            $table->decimal('amount', 18, 2);
            $table->decimal('tax_rate', 9, 4)->nullable();
            $table->decimal('tax_amount', 18, 2)->nullable();
            $table->decimal('total', 18, 2)->nullable();
            $table->decimal('paid', 18, 2)->nullable();
            $table->decimal('outstanding', 18, 2)->nullable();
            $table->string('status', 140)->nullable()->default('Awaiting Approval')->comment('one of: Awaiting Approval | Approved | Part Paid | Paid | Cancelled');
            $table->foreignId('entered_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('approved_on')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_bills');
    }
};
