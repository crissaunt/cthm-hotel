<?php

namespace App\Http\Resources;

use App\Models\Property;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Property
 */
class PropertyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'property_name' => $this->property_name,
            'short_code' => $this->short_code,
            'legal_name' => $this->legal_name,
            'property_kind' => $this->property_kind,
            'phone' => $this->phone,
            'email' => $this->email,
            'address_line' => $this->address_line,
            'city' => $this->city,
            'state' => $this->state,
            'country' => $this->country,
            'pincode' => $this->pincode,
            'timezone' => $this->timezone,
            'currency' => $this->currency,
            'checkin_time' => $this->checkin_time,
            'checkout_time' => $this->checkout_time,
            'locale' => $this->locale,
            'business_date' => $this->business_date?->toDateString(),
        ];
    }
}
