<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The manual file location (where a paper file was kept) and the fax number are no longer asked for on a booking.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guests', function (Blueprint $table) {
            $table->dropColumn(['manual_file_location', 'fax']);
        });
    }

    public function down(): void
    {
        Schema::table('guests', function (Blueprint $table) {
            $table->string('fax', 50)->nullable();
            $table->string('manual_file_location', 255)->nullable()->comment('where the paper file is kept');
        });
    }
};
