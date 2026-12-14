<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Folio (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/folio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('folios', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:FOLIO-{YYYY}-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $table->foreignId('guest_id')->nullable()->constrained('guests')->nullOnDelete();
            $table->string('guest_name')->nullable()->comment('copied from guest.full_name');
            $table->string('bill_to_name')->nullable();
            $table->boolean('billed_to_guest')->default(false);
            $table->foreignId('billed_company_id')->nullable()->constrained('corporate_accounts')->nullOnDelete();
            $table->string('status', 140)->nullable()->default('Open')->comment('one of: Open | Closed');
            $table->dateTime('opened_on')->nullable();
            $table->dateTime('closed_on')->nullable();
            $table->string('invoice_number')->nullable();
            $table->decimal('charges_total', 18, 2)->nullable();
            $table->decimal('tax_total', 18, 2)->nullable();
            $table->decimal('rounding_adjustment', 18, 2)->nullable();
            $table->decimal('grand_total', 18, 2)->nullable();
            $table->decimal('payments_total', 18, 2)->nullable();
            $table->decimal('balance', 18, 2)->nullable();
            $table->string('folio_type', 140)->nullable()->default('Guest')->comment('one of: Guest | Extra | Company | Group | Account');
            $table->string('payment_link_url')->nullable();
            $table->string('payment_link_id')->nullable();
            $table->decimal('payment_link_amount', 18, 2)->nullable();
            $table->foreignId('group_booking_id')->nullable()->constrained('group_bookings')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('folios');
    }
};
