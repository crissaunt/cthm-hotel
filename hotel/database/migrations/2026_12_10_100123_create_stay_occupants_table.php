<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stay Occupant (child rows of Reservation).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/stay_occupant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stay_occupants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->constrained('reservations')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->integer('guest_stated_age')->nullable();
            $table->string('full_name');
            $table->integer('age')->nullable();
            $table->string('gender', 140)->nullable()->comment('one of: Male | Female | Other');
            $table->string('nationality')->nullable()->default('Indian');
            $table->string('id_type')->nullable();
            $table->string('id_number')->nullable();
            $table->string('phone')->nullable();
            $table->string('id_file')->nullable();
            $table->string('photo')->nullable();
            $table->dateTime('arrived_at')->nullable();
            $table->dateTime('left_at')->nullable();
            $table->boolean('from_precheckin')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stay_occupants');
    }
};
