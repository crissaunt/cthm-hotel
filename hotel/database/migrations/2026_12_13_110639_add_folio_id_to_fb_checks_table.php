<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Links a check charged to a room to the guest folio it was posted to.
     */
    public function up(): void
    {
        Schema::table('fb_checks', function (Blueprint $table) {
            $table->foreignId('folio_id')->nullable()->after('payment_method')->constrained('folios')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('fb_checks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('folio_id');
        });
    }
};
