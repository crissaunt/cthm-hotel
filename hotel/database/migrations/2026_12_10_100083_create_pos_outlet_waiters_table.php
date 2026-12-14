<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS Outlet Waiter (child rows of POS Outlet).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/pos_outlet_waiter.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_outlet_waiters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pos_outlet_id')->constrained('pos_outlets')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->string('waiter_name');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_outlet_waiters');
    }
};
