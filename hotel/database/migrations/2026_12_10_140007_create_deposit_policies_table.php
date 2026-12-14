<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deposit_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('code', 140);
            $table->string('name');
            $table->string('deposit_type', 140)->default('Percent')->comment('one of: Percent | Amount | First Night');
            $table->decimal('deposit_value', 18, 4)->nullable();
            $table->integer('due_days_before')->nullable();
            $table->boolean('refundable')->default(true);
            $table->text('description')->nullable();
            $table->boolean('disabled')->default(false);
            $table->timestamps();
            $table->unique(['property_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deposit_policies');
    }
};
