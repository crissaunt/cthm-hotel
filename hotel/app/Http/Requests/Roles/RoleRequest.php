<?php

namespace App\Http\Requests\Roles;

use App\Models\Role;
use App\Support\Access\PermissionCatalogue;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RoleRequest extends FormRequest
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

        /** @var Role|null $role */
        $role = $this->route('role');

        $name = Rule::unique('roles', 'name');

        if ($role !== null) {
            $name->ignore($role);
        }

        return [
            'name' => [$required, 'string', 'max:100', $name],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', Rule::in(PermissionCatalogue::keys())],
        ];
    }
}
