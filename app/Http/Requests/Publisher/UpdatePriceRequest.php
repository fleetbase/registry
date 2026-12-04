<?php

namespace App\Http\Requests\Publisher;

use App\Models\Price;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * `{model: free|one_time, amount, currency?, sale_amount?, on_sale?}`; `currency` is USD (the default). Amounts are minor units
 * (cents). A sale amount is below the amount; `on_sale` turns it on.
 *
 * A subscription is `{model: subscription, plans: [{interval: month|year, amount}], trial_days?}`: one plan or one of
 * each, with an optional free trial of up to 30 days. Refused unless this registry sells subscriptions.
 */
class UpdatePriceRequest extends FormRequest
{
    /** Largest one-time price, or price of one billing period, in minor units. */
    public const MAX_AMOUNT = 100_000_00;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Listings are priced in USD only; the currency may be left out.
        $currency = $this->input('currency');
        $this->merge(['currency' => is_string($currency) && trim($currency) !== '' ? strtoupper(trim($currency)) : Price::CURRENCY]);
    }

    public function rules(): array
    {
        $subscription = $this->input('model') === Price::MODEL_SUBSCRIPTION;

        return [
            'model' => ['required', 'string', Rule::in(Price::MODELS), function (string $attribute, mixed $value, \Closure $fail) {
                if ($value === Price::MODEL_SUBSCRIPTION && ! Price::subscriptionsEnabled()) {
                    $fail('Subscriptions are not available on this registry yet.');
                }
            }],
            'amount' => ['nullable', 'required_if:model,'.Price::MODEL_ONE_TIME, 'integer', 'min:'.($this->input('model') === Price::MODEL_ONE_TIME ? 1 : 0), 'max:'.self::MAX_AMOUNT],
            'currency' => ['string', Rule::in([Price::CURRENCY])],
            'sale_amount' => $subscription ? ['nullable'] : ['nullable', 'integer', 'min:1', 'lt:amount'],
            'on_sale' => ['sometimes', 'boolean'],
            'plans' => [Rule::requiredIf($subscription), 'array', 'min:1', 'max:'.count(Price::INTERVALS)],
            'plans.*.interval' => ['required', 'string', Rule::in(Price::INTERVALS), 'distinct'],
            'plans.*.amount' => ['required', 'integer', 'min:1', 'max:'.self::MAX_AMOUNT],
            'trial_days' => ['nullable', 'integer', 'min:0', 'max:'.Price::MAX_TRIAL_DAYS],
        ];
    }

    public function messages(): array
    {
        return [
            'currency.in' => 'Extensions are priced in USD.',
            'plans.required' => 'A subscription needs a monthly price, a yearly price, or both.',
            'plans.*.interval.distinct' => 'A subscription has one monthly and one yearly price at most.',
            'trial_days.max' => 'A free trial lasts '.Price::MAX_TRIAL_DAYS.' days at most.',
        ];
    }

    /**
     * The plan amounts of a subscription request by interval: `['month' => 1900, 'year' => 19000]`.
     *
     * @return array<string, int>
     */
    public function planAmounts(): array
    {
        $amounts = [];
        foreach ((array) $this->input('plans', []) as $plan) {
            $amounts[(string) $plan['interval']] = (int) $plan['amount'];
        }

        return $amounts;
    }
}
