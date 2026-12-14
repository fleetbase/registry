<?php

namespace App\Mail;

use App\Models\ExtensionTransfer;
use App\Models\Organization;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells an organization's owners and admins about a transfer of a listing: that it was offered
 * to their organization, or that it completed (sent to both sides).
 */
class ExtensionTransferMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public const OFFERED = 'offered';

    public const COMPLETED = 'completed';

    /**
     * @param  Organization  $organization  the recipient's organization (one side of the transfer)
     */
    public function __construct(public ExtensionTransfer $transfer, public string $event, public Organization $organization, public ?string $name = null) {}

    public function envelope(): Envelope
    {
        $this->transfer->loadMissing(['extension', 'from', 'to']);
        $extension = $this->transfer->extension?->name ?? 'An extension';

        return new Envelope(subject: match (true) {
            $this->event === self::OFFERED => "{$extension} is offered to {$this->transfer->to?->name}",
            $this->receiving() => "{$extension} now belongs to {$this->transfer->to?->name}",
            default => "{$extension} was transferred to {$this->transfer->to?->name}",
        });
    }

    public function content(): Content
    {
        $this->transfer->loadMissing(['extension', 'from', 'to']);

        return new Content(
            markdown: 'mail.extension-transfer',
            with: [
                'name' => $this->name,
                'event' => $this->event,
                'receiving' => $this->receiving(),
                'extension' => $this->transfer->extension?->name ?? 'An extension',
                'slug' => $this->transfer->extension?->slug,
                'from' => $this->transfer->from?->name ?? 'its previous owner',
                'to' => $this->transfer->to?->name ?? 'another organization',
                'note' => $this->transfer->note,
                'keepAccess' => (bool) $this->transfer->keep_access,
                'immediate' => (bool) $this->transfer->immediate,
                'expiresAt' => $this->transfer->expires_at,
                'trustedPublishers' => $this->transfer->meta['trusted_publishers'] ?? 'none',
                'studioUrl' => url('/studio'),
                'transferId' => $this->transfer->public_id,
            ],
        );
    }

    /** Whether the recipient's organization is the one receiving the listing. */
    protected function receiving(): bool
    {
        return $this->organization->uuid === $this->transfer->to_organization_uuid;
    }
}
