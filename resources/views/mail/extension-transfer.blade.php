<x-mail::message>
@if ($event === 'offered')
# {{ $extension }} is offered to {{ $to }}

{{ $name ? 'Hi '.$name.',' : 'Hi,' }}

{{ $from }} wants to transfer {{ $extension }} to {{ $to }}. An owner or admin of {{ $to }} can accept or decline the offer in Studio.

@if ($note)
**Note from {{ $from }}:** {{ $note }}

@endif
If you accept, {{ $to }} owns the listing and its releases, and publishes its next versions. Its name, package names and existing installs stay as they are.
@if ($keepAccess)
{{ $from }} keeps access to install it.
@endif
@if ($expiresAt)

The offer expires on {{ $expiresAt->toFormattedDateString() }}.
@endif

<x-mail::button :url="$studioUrl">
Open Studio
</x-mail::button>
@elseif ($receiving)
# {{ $extension }} now belongs to {{ $to }}

{{ $name ? 'Hi '.$name.',' : 'Hi,' }}

{{ $extension }} was transferred from {{ $from }} to {{ $to }}{{ $immediate ? ' by Fleetbase staff' : '' }}. {{ $to }} now owns the listing and its releases.

@if ($trustedPublishers === 'kept')
Its trusted publishers were kept and now publish as the person who accepted the transfer.
@elseif ($trustedPublishers === 'removed')
Its trusted publishers were removed. Set them up again in Studio → Access to publish from GitHub Actions.
@endif
The next public release goes through a Fleetbase review.

<x-mail::button :url="$studioUrl">
Open Studio
</x-mail::button>
@else
# {{ $extension }} was transferred to {{ $to }}

{{ $name ? 'Hi '.$name.',' : 'Hi,' }}

{{ $extension }} was transferred from {{ $from }} to {{ $to }}{{ $immediate ? ' by Fleetbase staff' : '' }}. {{ $from }} no longer owns or publishes it.

@if ($keepAccess)
{{ $from }} keeps access to install it.
@else
{{ $from }} no longer has access to it unless {{ $to }} grants it.
@endif
@endif

Transfer id: `{{ $transferId }}`

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
