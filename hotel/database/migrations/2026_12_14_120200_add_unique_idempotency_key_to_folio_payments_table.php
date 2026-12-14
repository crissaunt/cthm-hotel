<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A booking deposit is posted once under the key "advance:{reservation id}". The unique index stops a second
     * copy even if two requests race. Nullable keys stay allowed: several NULLs can coexist.
     */
    public function up(): void
    {
        Schema::table('folio_payments', function (Blueprint $table) {
            $table->unique('idempotency_key');
        });
    }

    public function down(): void
    {
        Schema::table('folio_payments', function (Blueprint $table) {
            $table->dropUnique(['idempotency_key']);
        });
    }
};
