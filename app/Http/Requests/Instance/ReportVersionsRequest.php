<?php

namespace App\Http\Requests\Instance;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /v1/instances/me — an instance reports the versions it runs now (after an upgrade).
 */
class ReportVersionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'console_version' => ['nullable', 'string', 'max:64', 'required_without:api_version'],
            'api_version' => ['nullable', 'string', 'max:64', 'required_without:console_version'],
        ];
    }
}
