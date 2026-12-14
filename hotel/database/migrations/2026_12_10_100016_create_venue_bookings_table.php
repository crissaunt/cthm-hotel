<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Venue Booking (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/venue_booking.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('venue_bookings', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:EVT-{YYYY}-{####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('venue_id')->constrained('venues');
            $table->string('event_type', 140)->nullable()->default('Wedding')->comment('one of: Wedding | Reception | Sangeet | Mehendi | Engagement | Conference | Seminar | Training | Product Launch | Birthday | Anniversary | Corporate Offsite | Exhibition | Other');
            $table->string('event_name')->nullable();
            $table->string('status', 140)->nullable()->default('Enquiry')->comment('one of: Enquiry | Tentative | Confirmed | Completed | Cancelled | Lost');
            $table->date('enquiry_date')->nullable();
            $table->string('source', 140)->nullable()->default('Phone')->comment('one of: Walk-in | Phone | Email | Website | Referral | Travel Agent | Repeat Guest | Social | Other');
            $table->foreignId('sales_owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('follow_up_date')->nullable();
            $table->date('tentative_until')->nullable();
            $table->text('lost_reason')->nullable();
            $table->date('event_date');
            $table->date('end_date')->nullable();
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->string('session', 140)->nullable()->comment('one of: Morning | Afternoon | Evening | Full Day | Custom Hours');
            $table->decimal('billable_hours', 18, 6)->nullable();
            $table->string('setup_style', 140)->nullable()->default('Round Table')->comment('one of: Theatre | Classroom | U-Shape | Boardroom | Cluster | Round Table | Herringbone | Floating | Custom');
            $table->text('setup_notes')->nullable();
            $table->dateTime('setup_from')->nullable();
            $table->dateTime('teardown_by')->nullable();
            $table->string('customer_name');
            $table->foreignId('customer_id')->nullable()->constrained('guests')->nullOnDelete();
            $table->string('customer_phone')->nullable();
            $table->string('customer_email')->nullable();
            $table->date('customer_confirmed_on')->nullable();
            $table->string('customer_confirm_channel', 140)->nullable()->comment('one of: Phone | Email | WhatsApp');
            $table->string('customer_confirm_outcome', 140)->nullable()->comment('one of: Confirmed | Changes Requested | Declined');
            $table->text('customer_confirm_notes')->nullable();
            $table->foreignId('company_id')->nullable()->constrained('corporate_accounts')->nullOnDelete();
            $table->foreignId('travel_agent_id')->nullable()->constrained('travel_agents')->nullOnDelete();
            $table->string('billing_name')->nullable();
            $table->string('gstin')->nullable();
            $table->text('billing_address')->nullable();
            $table->string('place_of_supply')->nullable();
            $table->integer('attendees')->nullable();
            $table->integer('pax_guaranteed')->nullable();
            $table->integer('pax_actual')->nullable();
            $table->string('rate_basis', 140)->nullable()->default('Per Pax')->comment('one of: Per Pax | Per Plate | Lump Sum | Per Hour');
            $table->string('hall_deal', 140)->nullable()->default('Hall & Food')->comment('one of: Hall & Food | Hall free over a minimum spend | Hall rent only | Food only');
            $table->decimal('minimum_fnb_spend', 18, 2)->nullable();
            $table->decimal('fnb_spend', 18, 2)->nullable();
            $table->boolean('hall_waived')->default(false);
            $table->foreignId('green_room_id')->nullable()->constrained('rooms')->nullOnDelete();
            $table->date('green_room_from')->nullable();
            $table->date('green_room_to')->nullable();
            $table->boolean('green_room_complimentary')->default(true);
            $table->foreignId('green_room_block_id')->nullable()->constrained('room_blocks')->nullOnDelete();
            $table->decimal('venue_rental_list', 18, 2)->nullable();
            $table->decimal('venue_rental', 18, 2)->nullable();
            $table->decimal('subtotal', 18, 2)->nullable();
            $table->decimal('discount_amount', 18, 2)->nullable();
            $table->decimal('service_charge_percent', 9, 4)->nullable();
            $table->decimal('service_charge', 18, 2)->nullable();
            $table->decimal('taxable_amount', 18, 2)->nullable();
            $table->decimal('tax_amount', 18, 2)->nullable();
            $table->decimal('grand_total', 18, 2)->nullable();
            $table->decimal('non_chargeable_value', 18, 2)->nullable();
            $table->decimal('food_cost', 18, 2)->nullable();
            $table->decimal('service_cost', 18, 2)->nullable();
            $table->decimal('total_cost', 18, 2)->nullable();
            $table->decimal('input_tax_credit', 18, 2)->nullable();
            $table->boolean('itc_eligible')->default(false);
            $table->decimal('net_cost', 18, 2)->nullable();
            $table->decimal('gross_margin', 18, 2)->nullable();
            $table->decimal('margin_percent', 9, 4)->nullable();
            $table->decimal('quoted_amount', 18, 2)->nullable();
            $table->decimal('advance_received', 18, 2)->nullable();
            $table->decimal('balance_due', 18, 2)->nullable();
            $table->integer('quote_version')->nullable();
            $table->string('quote_number')->nullable();
            $table->date('quote_sent_on')->nullable();
            $table->dateTime('quote_emailed_on')->nullable();
            $table->date('quote_valid_till')->nullable();
            $table->string('beo_number')->nullable();
            $table->dateTime('beo_generated_on')->nullable();
            $table->string('invoice_number')->nullable();
            $table->date('invoice_date')->nullable();
            $table->date('contract_signed_on')->nullable();
            $table->text('payment_terms_note')->nullable();
            $table->unsignedBigInteger('folio_id')->nullable()->index();
            $table->boolean('posted_to_folio')->default(false);
            $table->decimal('refundable_deposit', 18, 2)->nullable();
            $table->decimal('deposit_held', 18, 2)->nullable();
            $table->decimal('damage_amount', 18, 2)->nullable();
            $table->text('damage_note')->nullable();
            $table->decimal('deposit_refunded', 18, 2)->nullable();
            $table->dateTime('closed_out_on')->nullable();
            $table->foreignId('closed_out_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('tasting_status', 140)->nullable()->comment('one of: Requested | Scheduled | Done | Waived');
            $table->dateTime('tasting_on')->nullable();
            $table->integer('tasting_pax')->nullable();
            $table->foreignId('tasting_chef_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('tasting_invited_on')->nullable();
            $table->text('tasting_notes')->nullable();
            $table->string('wifi_ssid')->nullable();
            $table->string('wifi_password')->nullable();
            $table->decimal('speed_test_mbps', 18, 6)->nullable();
            $table->text('av_notes')->nullable();
            $table->integer('staff_male')->nullable();
            $table->integer('staff_female')->nullable();
            $table->string('bar_setup', 140)->nullable()->comment('one of: No | Yes');
            $table->text('requirements')->nullable();
            $table->text('beo_notes')->nullable();
            $table->text('internal_notes')->nullable();
            $table->unsignedBigInteger('group_booking_id')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('venue_bookings');
    }
};
