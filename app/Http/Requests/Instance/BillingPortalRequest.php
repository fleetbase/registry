<?php

namespace App\Http\Requests\Instance;

use Illuminate\Foundation\Http\FormRequest;

/**
 * `{return_url}`: where Stripe's customer portal sends the operator back to.
 */
class BillingPortalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'return_url' => ['required', 'string', 'max:2000', 'url:http,https'],
        ];
    }
}
