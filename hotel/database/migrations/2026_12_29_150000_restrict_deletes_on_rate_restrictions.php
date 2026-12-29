<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A blank rate plan or room type on a rate restriction means "all". Blanking them when the plan or type is deleted
 * would widen the rule to the whole hotel, so the delete is refused instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rate_restrictions', function (Blueprint $table) {
            $table->dropForeign(['rate_plan_id']);
            $table->dropForeign(['room_type_id']);
            $table->foreign('rate_plan_id')->references('id')->on('rate_plans')->restrictOnDelete();
            $table->foreign('room_type_id')->references('id')->on('room_types')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('rate_restrictions', function (Blueprint $table) {
            $table->dropForeign(['rate_plan_id']);
            $table->dropForeign(['room_type_id']);
            $table->foreign('rate_plan_id')->references('id')->on('rate_plans')->nullOnDelete();
            $table->foreign('room_type_id')->references('id')->on('room_types')->nullOnDelete();
        });
    }
};
