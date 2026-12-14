<?php

namespace App\Http\Requests\Properties;

use App\Models\Property;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Create (POST) requires every field below. Update (PATCH) accepts any subset.
 * Country, timezone, currency and times are required on create so the
 * table's India defaults never apply by accident.
 */
class PropertyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('currency'))) {
            $this->merge(['currency' => strtoupper(trim($this->input('currency')))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        /** @var Property|null $property */
        $property = $this->route('property');

        $name = Rule::unique('properties', 'property_name');
        $code = Rule::unique('properties', 'short_code');

        if ($property !== null) {
            $name->ignore($property);
            $code->ignore($property);
        }

        return [
            'property_name' => [$required, 'string', 'max:255', $name],
            'short_code' => [$required, 'string', 'alpha_num', 'max:10', $code],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'property_kind' => ['nullable', Rule::in(['Hotel', 'Short Term Rental'])],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'address_line' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'state' => ['nullable', 'string', 'max:255'],
            'country' => [$required, 'string', 'max:100'],
            'pincode' => ['nullable', 'string', 'max:20'],
            'timezone' => [$required, 'string', 'timezone:all'],
            'currency' => [$required, 'alpha', 'size:3'],
            'checkin_time' => [$required, 'date_format:H:i'],
            'checkout_time' => [$required, 'date_format:H:i'],
            'locale' => ['nullable', 'string', 'max:20'],
        ];
    }
}
