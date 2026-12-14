<?php

namespace App\Mail;

use App\Models\InstanceClaim;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Sent to the address an instance named as its owner, with the single-use link that confirms it.
 *
 * The same email whether or not the address has an account. The only thing in it that the
 * instance chose is its host name, reduced to host-name characters: an instance's name and the
 * name it gave for the person are left out, so the registry never mails a stranger text an
 * instance wrote.
 */
class InstanceClaimMail extends Mailable
{
    use Queueable;

    public function __construct(public InstanceClaim $claim, public string $token) {}

    public function envelope(): Envelope
    {
        $host = static::displayHost($this->claim->instance?->hostname());

        return new Envelope(subject: $host
            ? "Confirm your Fleetbase install at {$host}"
            : 'Confirm your Fleetbase install');
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.instance-claim',
            with: [
                'host' => static::displayHost($this->claim->instance?->hostname()),
                'url' => url('/instances/link/'.$this->token),
                'expiresAt' => $this->claim->expires_at,
            ],
        );
    }

    /**
     * The host name when it is made of host-name characters only, else null.
     */
    public static function displayHost(?string $host): ?string
    {
        return is_string($host) && strlen($host) <= 191 && preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host) ? $host : null;
    }
}
