<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Review stamps and payment arrangement that the booking file checks. Each review records who did it and when.
     * The idempotency key is unique per property, so a repeated booking submission cannot create a second stay.
     */
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dateTime('guest_history_reviewed_at')->nullable();
            $table->foreignId('guest_history_reviewed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('special_requests_reviewed_at')->nullable();
            $table->foreignId('special_requests_reviewed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('special_requests_guaranteed')->default(false);
            $table->string('payment_arrangement', 40)->nullable()->comment('one of: Deposit paid | Pay at hotel | Bill to company');
            $table->unique(['property_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropUnique(['property_id', 'idempotency_key']);
            $table->dropConstrainedForeignId('guest_history_reviewed_by_id');
            $table->dropConstrainedForeignId('special_requests_reviewed_by_id');
            $table->dropColumn([
                'guest_history_reviewed_at',
                'special_requests_reviewed_at',
                'special_requests_guaranteed',
                'payment_arrangement',
            ]);
        });
    }
};
