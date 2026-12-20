<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Amendments carry a revision number, so a change made from a stale screen is refused. No-shows record how the
 * booking was guaranteed, which decides whether a no-show charge applies, and the charge they posted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->unsignedInteger('revision')->default(0);
            $table->string('guarantee_type', 60)->nullable();
            $table->string('guarantee_reference')->nullable();
            $table->timestamp('guaranteed_at')->nullable();
            $table->foreignId('guaranteed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('no_show_on')->nullable();
            $table->foreignId('no_show_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('no_show_fee', 18, 2)->nullable();
            $table->string('no_show_key', 100)->nullable();
            $table->string('no_show_fee_override_reason', 500)->nullable();
            $table->foreignId('no_show_fee_charge_id')->nullable()->constrained('folio_charges')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('no_show_fee_charge_id');
            $table->dropConstrainedForeignId('no_show_by_id');
            $table->dropConstrainedForeignId('guaranteed_by_id');
            $table->dropColumn(['revision', 'guarantee_type', 'guarantee_reference', 'guaranteed_at', 'no_show_on', 'no_show_fee', 'no_show_key', 'no_show_fee_override_reason']);
        });
    }
};
