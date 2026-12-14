<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('code', 140);
            $table->string('name');
            $table->string('source_type', 140)->default('Direct')->comment('one of: Direct | OTA | Travel Agent | Corporate | Walk-in | Phone | Email | Website');
            $table->decimal('commission_percent', 9, 4)->nullable();
            $table->text('description')->nullable();
            $table->boolean('disabled')->default(false);
            $table->timestamps();
            $table->unique(['property_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_sources');
    }
};
