<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_type_features', function (Blueprint $table) {
            $table->foreignId('room_type_id')->constrained('room_types')->cascadeOnDelete();
            $table->foreignId('room_feature_id')->constrained('room_features')->cascadeOnDelete();
            $table->primary(['room_type_id', 'room_feature_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_type_features');
    }
};
