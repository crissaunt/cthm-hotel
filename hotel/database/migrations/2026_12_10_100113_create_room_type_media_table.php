<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Room Type Media (child rows of Room Type).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/room_type_media.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_type_media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_type_id')->constrained('room_types')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->string('media_type', 140)->nullable()->default('Image')->comment('one of: Image | Video');
            $table->string('url');
            $table->string('caption')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_type_media');
    }
};
