<?php

use App\Models\Property;
use App\Support\SampleData;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('sample-data:remove {--property=HM : Short code of the property}', function (SampleData $sampleData) {
    $property = Property::query()->where('short_code', $this->option('property'))->firstOrFail();

    foreach ($sampleData->remove($property) as $what => $count) {
        $this->line(sprintf('  %-20s %d removed', str_replace('_', ' ', $what), $count));
    }

    $this->info("Sample data removed from {$property->property_name}. Real data was not touched.");
})->purpose('Remove the sample data added by HospitalitySampleDataSeeder');
