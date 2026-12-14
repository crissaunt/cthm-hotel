<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stay Addon (child rows of Reservation).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/stay_addon.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stay_addons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->constrained('reservations')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->foreignId('experience_id')->constrained('experiences');
            $table->string('description')->nullable();
            $table->decimal('qty', 18, 6)->nullable()->default(1);
            $table->decimal('rate', 18, 2)->nullable();
            $table->decimal('amount', 18, 2)->nullable();
            $table->decimal('gst_rate', 9, 4)->nullable();
            $table->decimal('levy_percent', 9, 4)->nullable();
            $table->boolean('posted')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stay_addons');
    }
};
