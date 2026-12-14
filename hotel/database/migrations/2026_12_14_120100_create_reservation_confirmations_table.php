<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per time staff confirmed a booking to the guest. Rows are never changed or removed, so every
     * confirmation and reconfirmation stays on record. The signature is a hash of the booking details that were confirmed.
     */
    public function up(): void
    {
        Schema::create('reservation_confirmations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->constrained('reservations')->cascadeOnDelete();
            $table->string('method', 40)->comment('one of: Phone | Email sent by staff | In person | Printed and handed over');
            $table->string('signature', 64);
            $table->foreignId('confirmed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('confirmed_at');
            $table->string('note', 500)->nullable();
            $table->timestamps();

            $table->index(['reservation_id', 'confirmed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_confirmations');
    }
};
