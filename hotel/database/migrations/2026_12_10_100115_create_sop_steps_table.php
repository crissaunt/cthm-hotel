<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SOP Step (child rows of SOP Template).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/sop_step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sop_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sop_template_id')->constrained('sop_templates')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->string('step_key');
            $table->string('step_type', 140)->nullable()->default('confirm')->comment('one of: auto_check | confirm | action | ask_guest');
            $table->string('title');
            $table->text('instruction')->nullable();
            $table->text('prompt_to_guest')->nullable();
            $table->boolean('is_blocking')->default(false);
            $table->integer('sequence')->nullable()->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sop_steps');
    }
};
