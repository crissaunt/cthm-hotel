<?php

namespace Database\Seeders;

use App\Models\BookingSource;
use App\Models\CancellationTier;
use App\Models\DepositPolicy;
use App\Models\Floor;
use App\Models\MarketSegment;
use App\Models\PaymentMethod;
use App\Models\Property;
use App\Models\RateCode;
use App\Models\RatePlan;
use App\Models\Room;
use App\Models\RoomFeature;
use App\Models\RoomType;
use App\Models\Season;
use App\Models\TransactionCode;
use App\Models\VipLevel;
use App\Support\Config\ConfigRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Sample hotel configuration for "Hospitality Management" (short code HM).
 *
 * Fills every configuration resource in dependency order. Re-running it updates the
 * same records rather than creating duplicates. Writes bypass ConfigController, so
 * no audit entries are recorded.
 */
class HospitalityConfigSeeder extends Seeder
{
    private const PROPERTY_CODE = 'HM';

    public function run(): void
    {
        $this->call(RoomTypeSeeder::class);

        $property = Property::query()->where('short_code', self::PROPERTY_CODE)->firstOrFail();

        DB::transaction(function () use ($property): void {
            $this->seedFloors($property);
            $this->seedRoomFeatures($property);
            $this->seedRooms($property);
            $this->seedRatePlansAndCodes($property);
            $this->seedSeasons($property);
            $this->seedDistribution($property);
            $this->seedFinance($property);
            $this->seedVipLevels($property);
        });
    }

    private function seedFloors(Property $property): void
    {
        foreach (['Ground floor' => 1, 'Second floor' => 2, 'Third floor' => 3] as $name => $order) {
            $this->upsert(Floor::class, ['property_id' => $property->id, 'floor_name' => $name], ['sort_order' => $order, 'disabled' => false]);
        }
    }

    private function seedRoomFeatures(Property $property): void
    {
        $features = [
            ['code' => 'WIFI', 'name' => 'Free Wi-Fi', 'description' => 'High-speed internet throughout the room.'],
            ['code' => 'MINIBAR', 'name' => 'Minibar', 'description' => 'Stocked minibar, charged to the folio when used.'],
            ['code' => 'BALCONY', 'name' => 'Balcony', 'description' => 'Private balcony with seating.'],
            ['code' => 'BATHTUB', 'name' => 'Bathtub', 'description' => 'Full bathtub in the bathroom.'],
        ];

        foreach ($features as $feature) {
            $this->upsert(RoomFeature::class, ['property_id' => $property->id, 'code' => $feature['code']], $feature + ['disabled' => false]);
        }

        $featuresByType = [
            'STD' => ['WIFI'],
            'DLX' => ['WIFI', 'MINIBAR', 'BALCONY'],
            'STE' => ['WIFI', 'MINIBAR', 'BALCONY', 'BATHTUB'],
        ];

        foreach ($featuresByType as $typeCode => $codes) {
            $type = $this->roomType($property, $typeCode);
            $ids = RoomFeature::query()->where('property_id', $property->id)->whereIn('code', $codes)->pluck('id');
            $type->features()->syncWithoutDetaching($ids);
        }
    }

    private function seedRooms(Property $property): void
    {
        $rooms = [
            ['101', 'STD', 'Ground floor'],
            ['102', 'STD', 'Ground floor'],
            ['201', 'DLX', 'Second floor'],
            ['202', 'DLX', 'Second floor'],
            ['301', 'STE', 'Third floor'],
        ];

        foreach ($rooms as [$number, $typeCode, $floor]) {
            $this->upsert(Room::class, ['property_id' => $property->id, 'room_number' => $number], [
                'room_type_id' => $this->roomType($property, $typeCode)->id,
                'floor' => $floor,
                'housekeeping_status' => 'Clean',
                'occupancy_status' => 'Vacant',
                'accessible' => false,
            ]);
        }
    }

    private function seedRatePlansAndCodes(Property $property): void
    {
        $plans = [
            'BAR' => ['rate_plan_name' => 'Best available rate', 'modifier_type' => 'Percent', 'modifier_value' => 0, 'billing_basis' => 'Nightly', 'is_default' => true],
            'CORP' => ['rate_plan_name' => 'Corporate rate', 'modifier_type' => 'Percent', 'modifier_value' => -10, 'billing_basis' => 'Nightly', 'is_default' => false],
            'EARLY' => ['rate_plan_name' => 'Early booking', 'modifier_type' => 'Percent', 'modifier_value' => -15, 'billing_basis' => 'Nightly', 'is_default' => false, 'cancellation_policy' => 'Non-refundable once booked.'],
        ];

        foreach ($plans as $code => $attributes) {
            $this->upsert(RatePlan::class, ['property_id' => $property->id, 'code' => $code], $attributes + ['disabled' => false]);
        }

        $codes = [
            'WEB' => ['name' => 'Website', 'rate_plan' => 'BAR', 'description' => 'Bookings made on the hotel website.'],
            'COR' => ['name' => 'Corporate', 'rate_plan' => 'CORP', 'description' => 'Negotiated rates for company accounts.'],
            'GRP' => ['name' => 'Group', 'rate_plan' => null, 'description' => 'Blocks of rooms for groups and events.'],
        ];

        foreach ($codes as $code => $attributes) {
            $planId = $attributes['rate_plan'] === null
                ? null
                : RatePlan::query()->where('property_id', $property->id)->where('code', $attributes['rate_plan'])->value('id');

            $this->upsert(RateCode::class, ['property_id' => $property->id, 'code' => $code], [
                'name' => $attributes['name'],
                'rate_plan_id' => $planId,
                'description' => $attributes['description'],
                'disabled' => false,
            ]);
        }
    }

    private function seedSeasons(Property $property): void
    {
        $seasons = [
            ['season_name' => 'Holiday season 2026', 'start_date' => '2026-12-15', 'end_date' => '2027-01-05', 'adjustment_type' => 'Percent', 'adjustment_value' => 20, 'priority' => 2, 'minimum_nights' => 2, 'is_holiday' => true],
            ['season_name' => 'Low season 2027', 'start_date' => '2027-04-01', 'end_date' => '2027-05-31', 'adjustment_type' => 'Percent', 'adjustment_value' => -10, 'priority' => 1, 'minimum_nights' => 1, 'is_holiday' => false],
        ];

        foreach ($seasons as $season) {
            $record = Season::query()->firstOrNew(['property_id' => $property->id, 'season_name' => $season['season_name']]);

            if (! $record->exists) {
                $record->setAttribute('code', ConfigRegistry::get('seasons')->nextCode());
            }

            $record->forceFill($season + ['property_id' => $property->id, 'disabled' => false, 'non_refundable' => false])->save();
        }
    }

    private function seedDistribution(Property $property): void
    {
        $segments = [
            'LEI' => ['name' => 'Leisure', 'description' => 'Individual holiday guests.'],
            'BUS' => ['name' => 'Corporate', 'description' => 'Business travellers from companies.'],
            'GRP' => ['name' => 'Group', 'description' => 'Tours, weddings and events.'],
        ];

        foreach ($segments as $code => $attributes) {
            $this->upsert(MarketSegment::class, ['property_id' => $property->id, 'code' => $code], $attributes + ['disabled' => false]);
        }

        $sources = [
            'DIR' => ['name' => 'Direct website', 'source_type' => 'Website', 'commission_percent' => 0],
            'OTA' => ['name' => 'Online travel agency', 'source_type' => 'OTA', 'commission_percent' => 15],
            'AGT' => ['name' => 'Travel agent', 'source_type' => 'Travel Agent', 'commission_percent' => 10],
            'WLK' => ['name' => 'Walk-in', 'source_type' => 'Walk-in', 'commission_percent' => 0],
            'PHN' => ['name' => 'Phone', 'source_type' => 'Phone', 'commission_percent' => 0],
        ];

        foreach ($sources as $code => $attributes) {
            $this->upsert(BookingSource::class, ['property_id' => $property->id, 'code' => $code], $attributes + ['disabled' => false]);
        }
    }

    private function seedFinance(Property $property): void
    {
        $transactionCodes = [
            'ROOM' => ['description' => 'Room charge', 'txn_type' => 'Revenue', 'charge_type' => 'Room', 'default_tax_rate' => 12, 'revenue_group' => 'Rooms'],
            'FNB' => ['description' => 'Food and beverage', 'txn_type' => 'Revenue', 'charge_type' => 'Food & Beverage', 'default_tax_rate' => 12, 'revenue_group' => 'F&B'],
            'MINI' => ['description' => 'Minibar', 'txn_type' => 'Revenue', 'charge_type' => 'Minibar', 'default_tax_rate' => 12, 'revenue_group' => 'Rooms'],
            'LAUNDRY' => ['description' => 'Laundry', 'txn_type' => 'Revenue', 'charge_type' => 'Laundry', 'default_tax_rate' => 12, 'revenue_group' => 'Other operated'],
            'SPA' => ['description' => 'Spa', 'txn_type' => 'Revenue', 'charge_type' => 'Spa', 'default_tax_rate' => 12, 'revenue_group' => 'Other operated'],
            'EARLY-CI' => ['description' => 'Early check-in', 'txn_type' => 'Revenue', 'charge_type' => 'Early Check-in', 'default_tax_rate' => 12, 'revenue_group' => 'Rooms'],
            'LATE-CO' => ['description' => 'Late check-out', 'txn_type' => 'Revenue', 'charge_type' => 'Late Checkout', 'default_tax_rate' => 12, 'revenue_group' => 'Rooms'],
            'EXTRA-GUEST' => ['description' => 'Extra guest', 'txn_type' => 'Revenue', 'charge_type' => 'Extra Guests', 'default_tax_rate' => 12, 'revenue_group' => 'Rooms'],
            'PAY-CASH' => ['description' => 'Cash payment', 'txn_type' => 'Payment', 'charge_type' => null, 'default_tax_rate' => 0, 'revenue_group' => null],
            'PAY-CARD' => ['description' => 'Card payment', 'txn_type' => 'Payment', 'charge_type' => null, 'default_tax_rate' => 0, 'revenue_group' => null],
            'PAY-BANK' => ['description' => 'Bank transfer', 'txn_type' => 'Payment', 'charge_type' => null, 'default_tax_rate' => 0, 'revenue_group' => null],
        ];

        foreach ($transactionCodes as $code => $attributes) {
            $this->upsert(TransactionCode::class, ['code' => $code], $attributes + ['property_id' => $property->id, 'is_alcohol' => false, 'disabled' => false]);
        }

        $methods = [
            'CASH' => ['name' => 'Cash', 'method_type' => 'Cash', 'transaction_code' => 'PAY-CASH', 'requires_reference' => false],
            'CARD' => ['name' => 'Credit or debit card', 'method_type' => 'Card', 'transaction_code' => 'PAY-CARD', 'requires_reference' => true],
            'BANK' => ['name' => 'Bank transfer', 'method_type' => 'Bank Transfer', 'transaction_code' => 'PAY-BANK', 'requires_reference' => true],
        ];

        foreach ($methods as $code => $attributes) {
            $transactionCodeId = TransactionCode::query()->where('code', $attributes['transaction_code'])->value('id');

            $this->upsert(PaymentMethod::class, ['property_id' => $property->id, 'code' => $code], [
                'name' => $attributes['name'],
                'method_type' => $attributes['method_type'],
                'transaction_code_id' => $transactionCodeId,
                'requires_reference' => $attributes['requires_reference'],
                'disabled' => false,
            ]);
        }

        $deposits = [
            'DEP50' => ['name' => '50% deposit', 'deposit_type' => 'Percent', 'deposit_value' => 50, 'due_days_before' => 7, 'refundable' => false],
            'DEP1N' => ['name' => 'First night deposit', 'deposit_type' => 'First Night', 'deposit_value' => null, 'due_days_before' => 3, 'refundable' => true],
        ];

        foreach ($deposits as $code => $attributes) {
            $this->upsert(DepositPolicy::class, ['property_id' => $property->id, 'code' => $code], $attributes + ['disabled' => false]);
        }

        $tiers = [
            ['label' => 'More than 14 days', 'days_before' => 14, 'charge_pct' => 0, 'idx' => 0],
            ['label' => '7 to 13 days', 'days_before' => 7, 'charge_pct' => 50, 'idx' => 1],
            ['label' => 'Less than 2 days', 'days_before' => 2, 'charge_pct' => 100, 'idx' => 2],
        ];

        foreach ($tiers as $tier) {
            $this->upsert(CancellationTier::class, ['property_id' => $property->id, 'days_before' => $tier['days_before']], $tier);
        }
    }

    private function seedVipLevels(Property $property): void
    {
        $levels = [
            'SILVER' => ['name' => 'Silver', 'sort_order' => 1, 'color' => '#9CA3AF', 'description' => 'Repeat guests with two or more stays.'],
            'GOLD' => ['name' => 'Gold', 'sort_order' => 2, 'color' => '#D4A017', 'description' => 'Frequent guests and corporate accounts.'],
            'PLATINUM' => ['name' => 'Platinum', 'sort_order' => 3, 'color' => '#35004B', 'description' => 'Top-tier guests who receive priority service.'],
        ];

        foreach ($levels as $code => $attributes) {
            $this->upsert(VipLevel::class, ['property_id' => $property->id, 'code' => $code], $attributes + ['disabled' => false]);
        }
    }

    private function roomType(Property $property, string $code): RoomType
    {
        return RoomType::query()->where('property_id', $property->id)->where('room_type_code', $code)->firstOrFail();
    }

    /**
     * @param  class-string<Model>  $model
     * @param  array<string, mixed>  $key
     * @param  array<string, mixed>  $attributes
     */
    private function upsert(string $model, array $key, array $attributes): void
    {
        $record = $model::query()->firstOrNew($key);
        $record->forceFill($attributes + $key)->save();
    }
}
