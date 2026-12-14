<?php

use App\Actions\TransferExtension;
use App\Models\Account;
use App\Models\Membership;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Studio pages that show a listing's transfer: Access (the offer), the Studio home (offers to
 * the account's organizations) and History (past changes of owner).
 */

beforeEach(function () {
    Mail::fake();
    [$this->account, $this->organization, $this->extension] = publisher();
    [$this->client, , $this->clientOwner] = clientOrganization();
});

it('gives Access the open offer and what blocks a transfer', function () {
    actingOnWebsite($this->account);

    $this->get("/studio/{$this->extension->slug}/access")->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Studio/Access')
            ->where('transfer.pending', null)
            ->where('transfer.blockers', [])
            ->where('transfer.can_manage', true));

    app(TransferExtension::class)->offer($this->extension, $this->client, $this->account, ['note' => 'Yours']);

    $this->get("/studio/{$this->extension->slug}/access")->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('transfer.pending.to.slug', $this->client->slug)
            ->where('transfer.pending.note', 'Yours')
            ->where('transfer.pending.can_cancel', true));
});

it('keeps the transfer from a publisher without the owner or admin role', function () {
    $publisher = Account::factory()->create();
    $publisher->organizations()->attach($this->organization->uuid, ['role' => Membership::ROLE_PUBLISHER]);
    actingOnWebsite($publisher);

    $this->get("/studio/{$this->extension->slug}/access")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('transfer', null)->whereNot('forbidden', null));
});

it('shows an offer on the Studio home of the receiving organization, also before it has listings', function () {
    $transfer = app(TransferExtension::class)->offer($this->extension, $this->client, $this->account);
    actingOnWebsite($this->clientOwner);

    $this->get('/studio')->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Studio/Index')
            ->has('extensions', 0)
            ->has('transfers', 1)
            ->where('transfers.0.id', $transfer->public_id)
            ->where('transfers.0.can_accept', true)
            ->where('transfers.0.extension.slug', $this->extension->slug)
            ->where('transfers.0.from.slug', $this->organization->slug));
});

it('lists changes of owner in the listing history of the new owner', function () {
    $action = app(TransferExtension::class);
    $transfer = $action->accept($action->offer($this->extension, $this->client, $this->account), $this->clientOwner);
    actingOnWebsite($this->clientOwner);

    $this->get("/studio/{$this->extension->slug}/history")->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Studio/History')
            ->where('extension.organization.slug', $this->client->slug)
            ->has('transfers', 1)
            ->where('transfers.0.id', $transfer->public_id)
            ->where('transfers.0.status', 'accepted')
            ->where('transfers.0.from.slug', $this->organization->slug)
            ->where('transfers.0.to.slug', $this->client->slug));

    // The previous owner no longer reaches the listing in Studio.
    actingOnWebsite($this->account);
    $this->get("/studio/{$this->extension->slug}/history")->assertNotFound();
});
