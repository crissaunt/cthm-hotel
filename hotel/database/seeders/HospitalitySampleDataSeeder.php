<?php

namespace Database\Seeders;

use App\Models\Property;
use App\Support\SampleData;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Busy-hotel sample data for "Hospitality Management" (short code HM): staff of every role, guests,
 * a month of stays around the business date, groups, folios, room states and blocks.
 *
 *   php artisan db:seed --class=HospitalitySampleDataSeeder   add (or refresh) the sample
 *   php artisan sample-data:remove                            take it all out again
 *
 * Every sample record is marked (see App\Support\SampleData), so real data is never changed or removed.
 */
class HospitalitySampleDataSeeder extends Seeder
{
    private const PROPERTY_CODE = 'HM';

    public function run(SampleData $sampleData): void
    {
        // Roles and permissions must exist before the sample staff can be given them.
        $this->call(RbacSeeder::class);

        $property = Property::query()->where('short_code', self::PROPERTY_CODE)->firstOrFail();

        if (! DB::table('room_types')->where('property_id', $property->id)->exists()) {
            $this->call(HospitalityConfigSeeder::class);
        }

        $counts = $sampleData->seed($property);

        $this->command?->info("Sample data added to {$property->property_name}:");
        foreach ($counts as $what => $count) {
            $this->command?->line(sprintf('  %-20s %d', str_replace('_', ' ', $what), $count));
        }
        $this->command?->line('  Staff log in with their @'.SampleData::EMAIL_DOMAIN.' email and the password "'.SampleData::PASSWORD.'".');
    }
}
