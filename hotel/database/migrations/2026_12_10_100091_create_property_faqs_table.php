<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Property FAQ (child rows of Property).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/property_faq.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_faqs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->string('question');
            $table->text('answer');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_faqs');
    }
};
