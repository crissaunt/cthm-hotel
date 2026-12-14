<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reservation (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/reservation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:RES-{YYYY}-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('guest_id')->constrained('guests');
            $table->string('guest_name')->nullable()->comment('copied from guest.full_name');
            $table->string('status', 140)->nullable()->default('Confirmed')->comment('one of: Waitlist | Inquiry | Quoted | Requested | Held | Pending Payment | Confirmed | Checked In | Checked Out | Cancelled | No Show');
            $table->string('source', 140)->nullable()->default('Manual')->comment('one of: Manual | AI Agent | Phone | Walk-in | OTA | Website | PMS');
            $table->string('channel')->nullable();
            $table->string('source_tag')->nullable();
            $table->string('ota_ref')->nullable();
            $table->string('ota_live_key')->nullable()->unique();
            $table->string('idempotency_key')->nullable();
            $table->dateTime('hold_expires_on')->nullable();
            $table->foreignId('room_type_id')->constrained('room_types');
            $table->foreignId('room_id')->nullable()->constrained('rooms')->nullOnDelete();
            $table->foreignId('sellable_unit_id')->nullable()->constrained('sellable_units')->nullOnDelete();
            $table->date('check_in_date');
            $table->date('check_out_date');
            $table->integer('nights')->nullable();
            $table->integer('adults')->nullable()->default(2);
            $table->integer('children')->nullable()->default(0);
            $table->dateTime('actual_check_in')->nullable();
            $table->dateTime('actual_check_out')->nullable();
            $table->date('check_out_business_date')->nullable();
            $table->date('booked_check_out_date')->nullable();
            $table->text('early_departure_reason')->nullable();
            $table->foreignId('checked_in_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('checked_in_at')->nullable();
            $table->foreignId('room_assigned_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('room_assigned_at')->nullable();
            $table->foreignId('keys_issued_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('keys_issued_at')->nullable();
            $table->integer('key_count')->nullable();
            $table->text('key_cards')->nullable();
            $table->boolean('room_charges_allowed')->default(true);
            $table->longText('checkin_steps')->nullable();
            $table->decimal('amount_before_tax', 18, 2)->nullable();
            $table->decimal('tax_amount', 18, 2)->nullable();
            $table->decimal('amount_after_tax', 18, 2)->nullable();
            $table->decimal('advance_paid', 18, 2)->nullable();
            $table->boolean('is_pay_at_hotel')->default(false);
            $table->text('special_requests')->nullable();
            $table->string('booking_type', 140)->nullable()->default('Individual')->comment('one of: Individual | Group | Corporate');
            $table->string('market_segment', 140)->nullable()->comment('one of: Corporate | Leisure | Group | MICE | Government | Wedding | Long Stay | Airline Crew | Complimentary | House Use');
            $table->foreignId('company_id')->nullable()->constrained('corporate_accounts')->nullOnDelete();
            $table->unsignedBigInteger('group_booking_id')->nullable()->index();
            $table->foreignId('itinerary_id')->nullable()->constrained('itineraries')->nullOnDelete();
            $table->boolean('pays_own_charges')->default(false);
            $table->foreignId('meal_plan_id')->nullable()->constrained('meal_plans')->nullOnDelete();
            $table->foreignId('rate_plan_id')->nullable()->constrained('rate_plans')->nullOnDelete();
            $table->foreignId('voucher_id')->nullable()->constrained('discount_vouchers')->nullOnDelete();
            $table->decimal('discount_amount', 18, 2)->nullable();
            $table->decimal('voucher_cap', 18, 2)->nullable();
            $table->boolean('auto_price')->default(true);
            $table->decimal('agreed_rate', 18, 2)->nullable();
            $table->string('price_kept_for')->nullable();
            $table->boolean('is_day_use')->default(false);
            $table->time('planned_check_in_time')->nullable();
            $table->time('planned_check_out_time')->nullable();
            $table->string('precheckin_token')->nullable();
            $table->string('precheckin_status', 140)->nullable()->default('Not Started')->comment('one of: Not Started | Submitted | Verified');
            $table->dateTime('precheckin_on')->nullable();
            $table->longText('precheckin_signature')->nullable();
            $table->boolean('precheckin_consent')->default(false);
            $table->string('id_document', 2048)->nullable()->comment('file path');
            $table->string('id_document_source', 140)->nullable()->comment('one of: Guest | Desk');
            $table->dateTime('id_document_on')->nullable();
            $table->boolean('id_document_discarded')->default(false);
            $table->foreignId('precheckin_verified_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('precheckin_verified_on')->nullable();
            $table->dateTime('precheckin_link_sent')->nullable();
            $table->string('eta')->nullable();
            $table->boolean('late_arrival')->default(false);
            $table->foreignId('travel_agent_id')->nullable()->constrained('travel_agents')->nullOnDelete();
            $table->decimal('commission_amount', 18, 2)->nullable();
            $table->string('booked_by_name')->nullable();
            $table->string('booked_by_phone')->nullable();
            $table->string('booker_relation', 140)->nullable()->comment('one of: Assistant | Family | Company Travel Desk | Travel Agent | Other');
            $table->string('contact_preference', 140)->nullable()->default('Guest')->comment('one of: Guest | Booker | Both');
            $table->string('cancellation_reason', 140)->nullable()->comment('one of: Guest request | Change of plans | Duplicate booking | Payment failed | Weather / travel disruption | Booked elsewhere | Other');
            $table->text('cancellation_note')->nullable();
            $table->string('cancellation_number')->nullable();
            $table->decimal('cancellation_fee', 18, 2)->nullable();
            $table->dateTime('cancelled_on')->nullable();
            $table->decimal('advance_due', 18, 2)->nullable();
            $table->string('payment_policy')->nullable();
            $table->longText('quote_snapshot')->nullable();
            $table->string('rate_lock_key')->nullable();
            $table->boolean('access_released')->default(false);
            $table->dateTime('access_released_on')->nullable();
            $table->string('arrival_mode', 140)->nullable()->comment('one of: Air | Road | Rail | Sea | Own vehicle');
            $table->string('arrival_ref')->nullable();
            $table->dateTime('arrival_datetime')->nullable();
            $table->boolean('pickup_required')->default(false);
            $table->string('pickup_note')->nullable();
            $table->string('departure_mode', 140)->nullable()->comment('one of: Air | Road | Rail | Sea | Own vehicle');
            $table->string('departure_ref')->nullable();
            $table->dateTime('departure_datetime')->nullable();
            $table->boolean('drop_required')->default(false);
            $table->string('drop_note')->nullable();
            $table->string('purpose', 140)->nullable()->comment('one of: Leisure | Business | Event / Wedding | Medical | Pilgrimage | Crew | Other');
            $table->integer('extra_beds')->nullable();
            $table->integer('over_capacity_guests')->nullable();
            $table->decimal('over_capacity_charge', 18, 2)->nullable();
            $table->text('over_capacity_reason')->nullable();
            $table->integer('pets')->nullable()->default(0);
            $table->boolean('levy_exempt')->default(false);
            $table->integer('infants')->nullable();
            $table->boolean('valet_parking')->default(false);
            $table->boolean('early_checkin')->default(false);
            $table->boolean('late_checkout')->default(false);
            $table->boolean('needs_accessible')->default(false);
            $table->boolean('needs_connecting')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservations');
    }
};
