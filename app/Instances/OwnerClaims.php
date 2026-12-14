<?php

namespace App\Instances;

use App\Mail\InstanceClaimMail;
use App\Models\Account;
use App\Models\Event;
use App\Models\Instance;
use App\Models\InstanceClaim;
use App\Models\Membership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Who owns an instance that registered itself.
 *
 * The instance names an email address; it does not prove it reads that mailbox. So naming an
 * address gives it nothing: no account is created and the instance is not attached to anything
 * that address already has. A single-use link goes to the address, and only opening it (creating
 * the account for that address, or signing in as the account that has it) makes that account the
 * owner of the instance's organization and links the instance.
 *
 * `request()` answers the same way whether or not the address has an account, and the email is
 * the same in both cases, so an instance cannot learn which addresses have accounts.
 */
class OwnerClaims
{
    /** A link was emailed. */
    public const SENT = 'sent';

    /** The same address was asked a moment ago; nothing more was sent. */
    public const ALREADY_SENT = 'already_sent';

    /** The address has been written to too often today: the claim waits, no email went out. */
    public const HELD = 'held';

    /** The instance has asked too often today. */
    public const TOO_MANY = 'too_many';

    /** The address said this instance is not theirs. */
    public const DECLINED = 'declined';

    /** The instance already has an owner. */
    public const LINKED = 'linked';

    /** A second request for the same address within this many minutes sends nothing. */
    public const RESEND_MINUTES = 10;

    /**
     * Ask the address to confirm it owns the instance. Returns one of the constants above; only
     * `TOO_MANY` and `LINKED` are worth telling the instance about.
     */
    public function request(Instance $instance, string $email, ?string $name = null, ?string $ip = null): string
    {
        InstanceClaim::eraseExpired();

        if ($instance->isLinked()) {
            return self::LINKED;
        }

        $hash = InstanceClaim::hashEmail($email);
        $claims = InstanceClaim::query()->where('instance_uuid', $instance->uuid);

        if ((clone $claims)->where('email_hash', $hash)->whereNotNull('declined_at')->exists()) {
            return self::DECLINED;
        }

        $recent = (clone $claims)->live()->where('email_hash', $hash)
            ->where('created_at', '>', now()->subMinutes(self::RESEND_MINUTES))
            ->exists();
        if ($recent) {
            return self::ALREADY_SENT;
        }

        if ((clone $claims)->where('created_at', '>', now()->subDay())->count() >= (int) config('registry.instances.claim_emails_per_instance', 5)) {
            return self::TOO_MANY;
        }

        $claim = InstanceClaim::open($instance, $email, $name, $ip);

        $mailed = InstanceClaim::query()
            ->where('email_hash', $hash)
            ->where('sent_at', '>', now()->subDay())
            ->count();
        if ($mailed >= (int) config('registry.instances.claim_emails_per_address', 3)) {
            Event::record('instance.owner_requested', $instance, $instance, ['claim' => $claim->uuid, 'sent' => false, 'reason' => 'address_limit'], $ip);

            return self::HELD;
        }

        try {
            Mail::to($claim->email)->send(new InstanceClaimMail($claim, $claim->plainTextToken));
            $claim->forceFill(['sent_at' => now()])->save();
        } catch (Throwable $e) {
            // A mail server that is down never fails a registration; the instance asks again later.
            report($e);
            Event::record('instance.owner_requested', $instance, $instance, ['claim' => $claim->uuid, 'sent' => false, 'reason' => 'mail_failed'], $ip);

            return self::HELD;
        }

        Event::record('instance.owner_requested', $instance, $instance, ['claim' => $claim->uuid, 'sent' => true], $ip);

        return self::SENT;
    }

    /**
     * The account that opened the link becomes the owner of the instance's organization and the
     * instance is linked. The caller has checked that the account is the one the link was sent to.
     *
     * @throws ClaimUnavailable when the link was used, expired or replaced meanwhile, or the instance is gone
     */
    public function confirm(InstanceClaim $claim, Account $account, ?string $ip = null): Instance
    {
        return DB::transaction(function () use ($claim, $account, $ip) {
            $claim = InstanceClaim::query()->whereKey($claim->getKey())->lockForUpdate()->first();
            $instance = $claim?->instance;

            if ($claim === null || ! $claim->isLive() || $instance === null || ! $instance->isActive() || $instance->organization === null) {
                throw new ClaimUnavailable;
            }

            if ($instance->isLinked()) {
                $claim->close('cancelled_at');

                throw new ClaimUnavailable;
            }

            Membership::query()->firstOrCreate(
                ['organization_uuid' => $instance->organization_uuid, 'account_uuid' => $account->uuid],
                ['role' => Membership::ROLE_OWNER],
            );

            $instance->forceFill(['linked_at' => now(), 'registered_by_account_uuid' => $account->uuid])->save();
            $claim->close('confirmed_at', ['confirmed_by_account_uuid' => $account->uuid]);

            Event::recordOrFail('instance.linked', $instance, $account, [
                'organization' => $instance->organization->public_id,
                'claim' => $claim->uuid,
            ], $ip);

            return $instance;
        });
    }

    /**
     * "This wasn't me": the link stops working and this instance cannot write to the address
     * again. The instance stays unlinked.
     */
    public function decline(InstanceClaim $claim, ?string $ip = null): void
    {
        if (! $claim->isLive()) {
            return;
        }

        $claim->close('declined_at');

        Event::record('instance.owner_declined', $claim->instance, null, ['claim' => $claim->uuid], $ip);
    }
}
