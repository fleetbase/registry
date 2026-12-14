<x-mail::message>
# Confirm your Fleetbase install

Hi,

@if ($host)
A Fleetbase install at **{{ $host }}** registered with {{ config('app.name') }} and named this address as its administrator.
@else
A Fleetbase install registered with {{ config('app.name') }} and named this address as its administrator.
@endif

Confirm that it is yours to manage it from your registry account: its extensions, licences and purchases. If you have no registry account yet, the link lets you set a password and creates one for this address.

<x-mail::button :url="$url">
Confirm this install
</x-mail::button>

The link works once and expires on {{ $expiresAt->toFormattedDateString() }}. The install already works without it: free extensions can be installed now. Buying extensions and private extensions need the confirmation.

If you did not install Fleetbase, open the link and choose "This wasn't me", or ignore this email. Nothing was created for this address, and nothing will be unless the link is used.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
