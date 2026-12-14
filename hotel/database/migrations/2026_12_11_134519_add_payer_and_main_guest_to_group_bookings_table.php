<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('group_bookings', function (Blueprint $table) {
            $table->string('main_guest_name', 255)->nullable()->after('group_name');
            $table->string('main_guest_phone', 50)->nullable()->after('main_guest_name');
            $table->string('payer', 20)->nullable()->comment('one of: guest | company')->after('main_guest_phone');
            $table->string('payer_name', 255)->nullable()->after('payer');
        });
    }

    public function down(): void
    {
        Schema::table('group_bookings', function (Blueprint $table) {
            $table->dropColumn(['main_guest_name', 'main_guest_phone', 'payer', 'payer_name']);
        });
    }
};
