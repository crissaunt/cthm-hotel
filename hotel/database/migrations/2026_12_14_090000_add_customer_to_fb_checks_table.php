<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Adds the customer of a takeaway or delivery check, and the address a delivery goes to.
     */
    public function up(): void
    {
        Schema::table('fb_checks', function (Blueprint $table) {
            $table->string('customer_name', 120)->nullable()->after('waiter');
            $table->string('customer_phone', 40)->nullable()->after('customer_name');
            $table->string('delivery_address', 500)->nullable()->after('customer_phone');
        });
    }

    public function down(): void
    {
        Schema::table('fb_checks', function (Blueprint $table) {
            $table->dropColumn(['customer_name', 'customer_phone', 'delivery_address']);
        });
    }
};
