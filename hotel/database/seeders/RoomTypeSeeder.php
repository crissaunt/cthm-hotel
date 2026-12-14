<?php

namespace Database\Seeders;

use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;

class RoomTypeSeeder extends Seeder
{
    /** Short code of the hotel these room types belong to. */
    private const PROPERTY_CODE = 'HM';

    public function run(): void
    {
        $property = Property::query()->where('short_code', self::PROPERTY_CODE)->firstOrFail();

        $types = [
            ['room_type_code' => 'STD', 'room_type_name' => 'Standard', 'room_category' => 'Private', 'base_price' => 2000],
            ['room_type_code' => 'DLX', 'room_type_name' => 'Deluxe', 'room_category' => 'Private', 'base_price' => 3500],
            ['room_type_code' => 'STE', 'room_type_name' => 'Suite', 'room_category' => 'Private', 'base_price' => 5000],
        ];

        Model::unguarded(function () use ($property, $types): void {
            foreach ($types as $type) {
                RoomType::query()->updateOrCreate(
                    ['property_id' => $property->id, 'room_type_code' => $type['room_type_code']],
                    $type + ['disabled' => false],
                );
            }
        });
    }
}
