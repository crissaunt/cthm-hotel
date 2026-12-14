<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banquet Checklist Template Task (child rows of Banquet Checklist Template).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/banquet_checklist_template_task.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banquet_checklist_template_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('banquet_checklist_template_id')->constrained('banquet_checklist_templates', 'id', 'banquet_checklist_te_banquet_checklist_template_fk')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->string('title');
            $table->integer('due_offset_days')->nullable()->default(3);
            $table->integer('sort_order')->nullable()->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banquet_checklist_template_tasks');
    }
};
