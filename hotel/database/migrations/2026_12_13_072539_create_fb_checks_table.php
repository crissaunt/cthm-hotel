<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A check (bill) run on the POS: one per table or takeaway order, open until it is settled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fb_checks', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('fb_outlet_id')->constrained('fb_outlets');
            $table->string('service', 40)->comment('one of: Dine In | Room Service | Takeaway | Delivery');
            $table->string('table_label', 40)->nullable();
            $table->unsignedSmallInteger('guests')->nullable();
            $table->string('waiter', 120)->nullable();
            $table->string('status', 20)->default('Open')->comment('one of: Open | Settled');
            $table->date('business_date');
            $table->decimal('total', 18, 2)->default(0);
            $table->string('payment_method', 40)->nullable();
            $table->string('opened_by', 255);
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();

            $table->index(['property_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fb_checks');
    }
};
