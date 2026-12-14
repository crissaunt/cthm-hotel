<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS Order (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/pos_order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_orders', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:ORD-{YYYY}-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('outlet_id')->constrained('pos_outlets');
            $table->string('status', 140)->nullable()->default('Placed')->comment('one of: Placed | Confirmed | Preparing | Delivered | Cancelled');
            $table->string('source', 140)->nullable()->default('Manual')->comment('one of: Manual | AI Agent | QR | Phone');
            $table->foreignId('room_id')->nullable()->constrained('rooms')->nullOnDelete();
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $table->decimal('order_total', 18, 2)->nullable();
            $table->string('levy_label')->nullable();
            $table->decimal('levy_percent', 9, 4)->nullable();
            $table->boolean('levy_taxable')->default(true);
            $table->decimal('levy_amount', 18, 2)->nullable();
            $table->boolean('prices_include_tax')->default(false);
            $table->boolean('prices_include_levy')->default(false);
            $table->decimal('menu_discount', 18, 2)->nullable();
            $table->decimal('menu_total', 18, 2)->nullable();
            $table->decimal('menu_tax_percent', 9, 4)->nullable();
            $table->decimal('menu_tax', 18, 2)->nullable();
            $table->boolean('posted_to_folio')->default(false);
            $table->text('notes')->nullable();
            $table->string('allergy_note')->nullable();
            $table->foreignId('captain_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('waiter')->nullable();
            $table->foreignId('settled_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('table_no')->nullable();
            $table->decimal('discount_amount', 18, 2)->nullable();
            $table->string('discount_reason')->nullable();
            $table->boolean('kot_fired')->default(false);
            $table->decimal('subtotal', 18, 2)->nullable();
            $table->string('order_type', 140)->nullable()->default('Dine In')->comment('one of: Dine In | Room Service | Takeaway | Delivery');
            $table->integer('kot_no')->nullable();
            $table->dateTime('accepted_at')->nullable();
            $table->boolean('paid')->default(false);
            $table->string('payment_mode', 140)->nullable()->comment('one of: Cash | Card | UPI | QRIS | Alipay | WeChat Pay | Bank Transfer');
            $table->string('card_network', 140)->nullable()->comment('one of: Visa | Mastercard | RuPay | American Express | Diners Club | Discover | JCB | UnionPay | Maestro | Mir | Elo | Other');
            $table->string('card_last4')->nullable();
            $table->decimal('paid_amount', 18, 2)->nullable();
            $table->decimal('paid_tax', 18, 2)->nullable();
            $table->decimal('refunded_amount', 18, 2)->nullable();
            $table->integer('guests')->nullable();
            $table->string('customer_name')->nullable();
            $table->string('customer_phone')->nullable();
            $table->text('delivery_address')->nullable();
            $table->boolean('nc')->default(false);
            $table->string('nc_authorized_by')->nullable();
            $table->text('nc_note')->nullable();
            $table->longText('last_kot_ticket')->nullable();
            $table->foreignId('guest_id')->nullable()->constrained('guests')->nullOnDelete();
            $table->text('cancel_reason')->nullable();
            $table->foreignId('cancelled_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancel_approved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('business_date')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_orders');
    }
};
