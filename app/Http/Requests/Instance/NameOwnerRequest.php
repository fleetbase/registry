<?php

namespace App\Http\Requests\Instance;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /v1/instances/me/owner — an unlinked instance names (or names again) its owner.
 */
class NameOwnerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email:rfc', 'max:191'],
            'name' => ['nullable', 'string', 'max:120'],
            // Renames the instance's organization while nobody owns it (it was named after the app).
            'organization_name' => ['nullable', 'string', 'max:120'],
        ];
    }
}
