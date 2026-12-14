<?php

namespace App\Http\Requests\RoleProfiles;

use App\Models\RoleProfile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RoleProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        /** @var RoleProfile|null $profile */
        $profile = $this->route('roleProfile');

        $name = Rule::unique('role_profiles', 'name');

        if ($profile !== null) {
            $name->ignore($profile);
        }

        return [
            'name' => [$required, 'string', 'max:100', $name],
            'description' => ['nullable', 'string', 'max:255'],
            'role_ids' => ['sometimes', 'array'],
            'role_ids.*' => ['integer', 'exists:roles,id'],
        ];
    }
}
