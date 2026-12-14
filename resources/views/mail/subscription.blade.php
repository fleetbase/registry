<x-mail::message>
@switch($kind)
@case('started')
# Your free trial of {{ $extension }} has started

{{ $organization }} can install {{ $extension }} from the console's Extensions page now.

The trial runs until **{{ $trialEnd }}**. After that the subscription costs **{{ $price }}**, plus any tax, and the card you gave is charged. Cancel before then and you pay nothing.
@break

@case('receipt')
# {{ $first ? 'Thanks for subscribing to '.$extension : 'Your subscription to '.$extension.' has renewed' }}

**Paid:** {{ $paid }}

{{ $organization }}'s subscription is paid until **{{ $periodEnd }}** and renews then at {{ $price }}, plus any tax.{{ $first ? ' Install '.$extension." from the console's Extensions page." : '' }}

@if ($receiptUrl)
<x-mail::button :url="$receiptUrl">
View the receipt
</x-mail::button>
@endif
@break

@case('payment_failed')
# We could not renew your subscription to {{ $extension }}

The card for {{ $organization }}'s subscription was declined. Nothing changes yet: {{ $extension }} keeps working while we try the card again over the next two weeks.

Update the card to keep the subscription. If no payment succeeds, the subscription ends and {{ $extension }} gets no more updates or new installs.

<x-mail::button :url="$billingUrl">
Update the card
</x-mail::button>
@break

@case('trial_ending')
# Your free trial of {{ $extension }} ends soon

The trial ends on **{{ $trialEnd }}**. The card you gave is then charged **{{ $price }}**, plus any tax, and the subscription renews at that price.

To stop before the first charge, cancel the subscription on the billing page or in your console.
@break

@case('cancel_scheduled')
# Your subscription to {{ $extension }} will end on {{ $periodEnd }}

@if ($reason === 'publisher_payouts')
The publisher of {{ $extension }} cannot take payments right now, so the subscription will not renew. You are not charged again.
@elseif ($reason === 'listing')
{{ $extension }} is no longer sold on the registry, so the subscription will not renew. You are not charged again.
@elseif ($reason === 'staff')
Fleetbase cancelled the subscription, and it will not renew. You are not charged again.
@else
The subscription was cancelled and will not renew. You are not charged again.
@endif

{{ $organization }} keeps {{ $extension }} until **{{ $periodEnd }}**.

@if ($reason === null || $reason === 'buyer')
You can resume the subscription before then on the billing page or in your console.
@endif
@break

@default
# Your subscription to {{ $extension }} has ended

@if ($reason === 'unbillable')
The renewal could not be billed because the publisher of {{ $extension }} cannot take payments right now. You were not charged.
@elseif ($reason === 'refunded')
The latest payment was refunded in full, so the subscription ended.
@elseif ($reason === 'disputed')
The latest payment was disputed with the card issuer, so the subscription ended.
@elseif ($reason === 'staff')
Fleetbase ended the subscription.
@endif

{{ $extension }} gets no more updates or new installs for {{ $organization }}. To use it again, subscribe from its page or from your console.
@endswitch

@if ($kind !== 'payment_failed')
{{ $organization }}'s subscriptions, card and invoices are on the [billing page]({{ $billingUrl }}).
@endif

Subscription id: `{{ $subscriptionId }}`

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
