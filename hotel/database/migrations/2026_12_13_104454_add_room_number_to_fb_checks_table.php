<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Adds the room a room-service check is delivered to.
     */
    public function up(): void
    {
        Schema::table('fb_checks', function (Blueprint $table) {
            $table->string('room_number', 20)->nullable()->after('table_label');
        });
    }

    public function down(): void
    {
        Schema::table('fb_checks', function (Blueprint $table) {
            $table->dropColumn('room_number');
        });
    }
};
