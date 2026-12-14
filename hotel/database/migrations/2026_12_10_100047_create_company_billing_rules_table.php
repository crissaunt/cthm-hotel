<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Company Billing Rule (child rows of Corporate Account).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/company_billing_rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_billing_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('corporate_account_id')->constrained('corporate_accounts')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->string('charge_type', 140)->comment('one of: Room | Meal Plan | Food & Beverage | Minibar | Laundry | Spa | Early Check-in | Late Checkout | Discount | Misc');
            $table->string('pay_by', 140)->default('Company')->comment('one of: Company | Guest');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_billing_rules');
    }
};
