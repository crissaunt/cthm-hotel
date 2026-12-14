<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Foreign keys between tables that reference each other (or a table created
 * after them). They can only be added once both tables exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recreation_visits', function (Blueprint $table) {
            $table->foreign('booking_id')->references('id')->on('recreation_bookings');
        });
        Schema::table('reservations', function (Blueprint $table) {
            $table->foreign('group_booking_id')->references('id')->on('group_bookings');
        });
        Schema::table('venue_bookings', function (Blueprint $table) {
            $table->foreign('folio_id')->references('id')->on('folios');
            $table->foreign('group_booking_id')->references('id')->on('group_bookings');
        });
    }

    public function down(): void
    {
        Schema::table('recreation_visits', function (Blueprint $table) {
            $table->dropForeign(['booking_id']);
        });
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropForeign(['group_booking_id']);
        });
        Schema::table('venue_bookings', function (Blueprint $table) {
            $table->dropForeign(['folio_id']);
            $table->dropForeign(['group_booking_id']);
        });
    }
};
