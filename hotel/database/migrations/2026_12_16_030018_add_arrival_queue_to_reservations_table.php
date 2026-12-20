<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Early arrival queue: a guest with a confirmed booking who has arrived before their room is ready.
 * The booking itself stays Confirmed; these columns record the arrival, the wait and its outcome.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dateTime('queued_at')->nullable()->comment('when the guest arrived and joined the early arrival queue');
            $table->dateTime('queue_ended_at')->nullable()->comment('when the guest left the queue: checked in or removed');
            $table->dateTime('queue_expected_ready_at')->nullable()->comment('the time the guest was told the room should be ready');
            $table->boolean('queue_rush')->default(false)->comment('moved to the top of the queue by the front desk');
            $table->string('queue_contact', 50)->nullable();
            $table->string('queue_note', 255)->nullable()->comment('luggage tag, where the guest is waiting');
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropColumn(['queued_at', 'queue_ended_at', 'queue_expected_ready_at', 'queue_rush', 'queue_contact', 'queue_note']);
        });
    }
};
