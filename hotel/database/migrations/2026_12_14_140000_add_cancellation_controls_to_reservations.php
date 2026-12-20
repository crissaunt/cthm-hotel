<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cancellation controls: the cancellation policy fixed when a booking is made, who cancelled and on whose request,
 * one cancellation number per booking, and an append-only history of reservation changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('reservations')
            ->whereNotNull('cancellation_number')
            ->groupBy('cancellation_number')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('cancellation_number');

        if ($duplicates->isNotEmpty()) {
            // Not fixed silently: someone must decide which booking keeps the number.
            throw new RuntimeException('Duplicate cancellation numbers must be resolved first: '.$duplicates->implode(', '));
        }

        Schema::table('reservations', function (Blueprint $table) {
            $table->json('cancellation_policy')->nullable()->comment('the policy in force when the booking was made');
            $table->foreignId('cancelled_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancellation_requested_by')->nullable();
            $table->string('cancellation_channel', 40)->nullable();
            $table->string('cancellation_key', 100)->nullable();
            $table->string('cancellation_fee_override_reason', 500)->nullable();
            $table->foreignId('cancellation_fee_charge_id')->nullable()->constrained('folio_charges')->restrictOnDelete();
            $table->unique('cancellation_number');
        });

        Schema::create('reservation_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties')->restrictOnDelete();
            $table->foreignId('reservation_id')->constrained('reservations')->restrictOnDelete();
            $table->string('action', 40);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('requested_by')->nullable();
            $table->string('channel', 40)->nullable();
            $table->string('reason')->nullable();
            $table->text('note')->nullable();
            $table->json('related')->nullable()->comment('ids of folio rows this change posted');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['reservation_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_changes');

        Schema::table('reservations', function (Blueprint $table) {
            $table->dropUnique(['cancellation_number']);
            $table->dropConstrainedForeignId('cancellation_fee_charge_id');
            $table->dropConstrainedForeignId('cancelled_by_id');
            $table->dropColumn(['cancellation_policy', 'cancellation_requested_by', 'cancellation_channel', 'cancellation_key', 'cancellation_fee_override_reason']);
        });
    }
};
