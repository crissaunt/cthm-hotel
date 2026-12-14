<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Experience (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/experience.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('experiences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('experience_name');
            $table->string('category', 140)->nullable()->comment('one of: Spa | Tour | Dining | Activity | Transport | Other');
            $table->decimal('price', 18, 2)->nullable();
            $table->string('duration')->nullable();
            $table->decimal('gst_rate', 9, 4)->nullable()->default(18);
            $table->text('description')->nullable();
            $table->string('image_url')->nullable();
            $table->boolean('show_on_booking_page')->default(true);
            $table->boolean('disabled')->default(false);
            $table->timestamps();
            $table->unique(['property_id', 'experience_name']);  // Kamra names it {property}-{experience_name}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('experiences');
    }
};
