<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banquet Menu Course (child rows of Banquet Menu).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/banquet_menu_course.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banquet_menu_courses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('banquet_menu_id')->constrained('banquet_menus')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->string('course');
            $table->text('dishes')->nullable();
            $table->integer('choice_of')->nullable();
            $table->boolean('is_live_counter')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banquet_menu_courses');
    }
};
