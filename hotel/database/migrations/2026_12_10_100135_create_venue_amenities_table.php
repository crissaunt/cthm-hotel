<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Venue Amenity (child rows of Venue).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/venue_amenity.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('venue_amenities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('venue_id')->constrained('venues')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->string('amenity');
            $table->string('category', 140)->nullable()->default('Climate')->comment('one of: Climate | Power | Audio Visual | Parking | Access | Service | Kitchen | Safety | Other');
            $table->boolean('included')->default(true);
            $table->decimal('rate', 18, 2)->nullable();
            $table->string('uom', 140)->nullable()->default('Per Event')->comment('one of: Per Event | Per Hour | Per Day | Per Pax | Per Unit');
            $table->string('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('venue_amenities');
    }
};
