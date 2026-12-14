<?php

use App\Mail\SubscriptionMail;
use App\Models\Account;
use App\Models\Checkout;
use App\Models\Event;
use App\Models\Membership;
use App\Models\Subscription;
use Illuminate\Support\Facades\Mail;

/**
 * The buyer's side of a running subscription: [subscription, account (owner), organization, listing, instance].
 */
function subscriber(): array
{
    [$subscription, , $organization, $listing, $checkout] = runningSubscription();

    return [$subscription, $organization->accounts()->first(), $organization, $listing, $checkout->instance];
}

beforeEach(function () {
    Mail::fake();
    config(['registry.commerce.subscriptions.enabled' => true, 'registry.commerce.tax.enabled' => true, 'registry.public_url' => 'https://registry.example']);
});

it('lists an organization\'s subscriptions for its billing members', function () {
    [$subscription, $account, $organization, $listing] = subscriber();
    actingAsAccount($account);

    $this->getJson("/v1/organizations/{$organization->slug}/billing/subscriptions")
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.id', $subscription->public_id)
        ->assertJsonPath('0.extension.slug', $listing->slug)
        ->assertJsonPath('0.organization.slug', $organization->slug)
        ->assertJsonPath('0.status', 'active')
        ->assertJsonPath('0.interval', 'month')
        ->assertJsonPath('0.amount', 1900)
        ->assertJsonPath('0.currency', 'USD')
        ->assertJsonPath('0.cancel_at_period_end', false)
        ->assertJsonPath('0.cancel_reason', null)
        ->assertJsonPath('0.receipt_url', 'https://pay.stripe.com/receipts/payment/CAcaFwoVYWNjdF8xUWZMbVQ')
        ->assertJsonPath('0.licence.kind', 'paid')
        ->assertJsonPath('0.licence.max_activations', 5)
        ->assertJsonMissingPath('0.stripe_subscription_id')
        ->assertJsonMissingPath('0.meta');

    $this->getJson("/v1/organizations/{$organization->slug}/billing/licences")
        ->assertOk()
        ->assertJsonPath('0.subscription.id', $subscription->public_id)
        ->assertJsonPath('0.subscription.status', 'active')
        ->assertJsonPath('0.subscription.amount', 1900)
        ->assertJsonPath('0.subscription.cancel_at_period_end', false);

    $member = Account::factory()->create();
    $member->organizations()->attach($organization->uuid, ['role' => Membership::ROLE_PUBLISHER]);
    actingAsAccount($member);
    $this->getJson("/v1/organizations/{$organization->slug}/billing/subscriptions")
        ->assertForbidden()
        ->assertExactJson(['errors' => ['Only organization owners, admins and billing members can manage subscriptions.']]);
    $this->postJson("/v1/organizations/{$organization->slug}/billing/subscriptions/{$subscription->public_id}/cancel")->assertForbidden();
    $this->postJson("/v1/organizations/{$organization->slug}/billing/portal")->assertForbidden();
});

it('cancels at the end of the paid period from the website, and resumes', function () {
    [$subscription, $account, $organization] = subscriber();
    actingAsAccount($account);
    $path = "/v1/organizations/{$organization->slug}/billing/subscriptions/{$subscription->public_id}";

    $this->postJson("{$path}/cancel")
        ->assertOk()
        ->assertJsonPath('id', $subscription->public_id)
        ->assertJsonPath('status', 'active')
        ->assertJsonPath('cancel_at_period_end', true)
        ->assertJsonPath('cancel_reason', 'buyer');

    $sent = stripe()->sent('post', '/v1/subscriptions/sub_1QfLmTSubscription01');
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['params'])->toBe(['cancel_at_period_end' => 'true', 'metadata' => ['cancel_reason' => 'buyer']])
        ->and($subscription->refresh()->cancel_at_period_end)->toBeTrue()
        ->and(holdsLicence($subscription->extension, $organization))->toBeTrue()
        ->and(Event::where('kind', 'subscription.cancel_requested')->sole()->payload)->toBe(['source' => 'website']);
    Mail::assertSent(SubscriptionMail::class, fn ($mail) => $mail->kind === SubscriptionMail::CANCEL_SCHEDULED && $mail->hasTo('buyer@globex.example'));

    // Asking again changes nothing.
    $this->postJson("{$path}/cancel")->assertOk()->assertJsonPath('cancel_at_period_end', true);
    expect(stripe()->sent('post', '/v1/subscriptions/sub_1QfLmTSubscription01'))->toHaveCount(1);

    $this->postJson("{$path}/resume")
        ->assertOk()
        ->assertJsonPath('cancel_at_period_end', false)
        ->assertJsonPath('cancel_reason', null);
    expect(stripe()->sent('post', '/v1/subscriptions/sub_1QfLmTSubscription01')[1]['params'])->toBe(['cancel_at_period_end' => 'false', 'metadata' => ['cancel_reason' => '']])
        ->and($subscription->refresh()->cancel_at_period_end)->toBeFalse();

    $this->postJson("{$path}/resume")->assertOk();
    expect(stripe()->sent('post', '/v1/subscriptions/sub_1QfLmTSubscription01'))->toHaveCount(2);
});

it('does not resume a subscription that ends because its publisher cannot be paid, or one that ended', function () {
    [$subscription, $account, $organization] = subscriber();
    actingAsAccount($account);
    $path = "/v1/organizations/{$organization->slug}/billing/subscriptions/{$subscription->public_id}";

    stripeWebhook('account.updated', stripeFixture('account_pending', ['details_submitted' => true]), ['account' => 'acct_1QfLmTPublisher01'], 'whsec_test_connect')->assertOk();
    actingAsAccount($account);
    $this->postJson("{$path}/resume")
        ->assertStatus(409)
        ->assertExactJson(['errors' => ['This subscription cannot be resumed: its publisher cannot take payments right now.']]);

    stripeWebhook('customer.subscription.deleted', stripeSubscription(Checkout::sole(), ['status' => 'canceled', 'ended_at' => now()->getTimestamp()]))->assertOk();
    actingAsAccount($account);
    $this->postJson("{$path}/resume")->assertStatus(409)->assertExactJson(['errors' => ['This subscription has ended. Subscribe again from the extension\'s page.']]);
    $this->postJson("{$path}/cancel")->assertStatus(409)->assertExactJson(['errors' => ['This subscription has already ended.']]);
    $this->postJson("/v1/organizations/{$organization->slug}/billing/subscriptions/sub_unknown/cancel")->assertNotFound();
});

it('opens Stripe\'s portal for the organization\'s customer', function () {
    [, $account, $organization] = subscriber();
    actingAsAccount($account);

    $this->postJson("/v1/organizations/{$organization->slug}/billing/portal")
        ->assertOk()
        ->assertExactJson(['url' => 'https://billing.stripe.com/p/session/test_portal']);
    expect(stripe()->sent('post', '/v1/billing_portal/sessions')[0]['params'])->toBe([
        'customer' => $organization->refresh()->stripe_customer_id,
        'return_url' => "https://registry.example/account/billing/{$organization->slug}",
    ]);

    config(['services.stripe.portal_configuration' => 'bpc_registry']);
    $this->postJson("/v1/organizations/{$organization->slug}/billing/portal")->assertOk();
    expect(stripe()->sent('post', '/v1/billing_portal/sessions')[1]['params']['configuration'])->toBe('bpc_registry');

    // An organization that never subscribed has no customer to manage.
    [$other, $otherOrganization] = buyerOrganization();
    actingAsAccount($other);
    $this->postJson("/v1/organizations/{$otherOrganization->slug}/billing/portal")
        ->assertStatus(409)
        ->assertExactJson(['errors' => ["{$otherOrganization->name} has no subscriptions to manage yet."]]);
});

it('lets a console list, cancel and resume its organization\'s subscriptions', function () {
    [$subscription, , $organization, $listing, $instance] = subscriber();
    actingAsInstance($instance);

    $this->getJson('/v1/instances/me/subscriptions')
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.id', $subscription->public_id)
        ->assertJsonPath('0.extension.slug', $listing->slug)
        ->assertJsonPath('0.status', 'active');

    $this->getJson('/v1/instances/me')
        ->assertOk()
        ->assertJsonPath('licences.0.subscription.id', $subscription->public_id)
        ->assertJsonPath('licences.0.subscription.interval', 'month')
        ->assertJsonPath('licences.0.subscription.cancel_at_period_end', false);

    $this->postJson("/v1/instances/me/subscriptions/{$subscription->public_id}/cancel")
        ->assertOk()
        ->assertJsonPath('cancel_at_period_end', true)
        ->assertJsonPath('cancel_reason', 'buyer');
    expect(Event::where('kind', 'subscription.cancel_requested')->sole()->payload)->toBe(['source' => 'instance']);

    $this->postJson("/v1/instances/me/subscriptions/{$subscription->public_id}/resume")
        ->assertOk()
        ->assertJsonPath('cancel_at_period_end', false);

    // Another organization's instance does not see or touch it.
    [, $stranger] = buyerOrganization();
    actingAsInstance(buyerInstance($stranger));
    $this->getJson('/v1/instances/me/subscriptions')->assertOk()->assertExactJson([]);
    $this->postJson("/v1/instances/me/subscriptions/{$subscription->public_id}/cancel")->assertNotFound();
    expect($subscription->refresh()->cancel_at_period_end)->toBeFalse();
});

it('opens the portal from a console only for a return URL on its host', function () {
    [, , $organization, , $instance] = subscriber();
    actingAsInstance($instance);

    $this->postJson('/v1/instances/me/billing/portal', ['return_url' => 'https://console.example/extensions/purchased'])
        ->assertOk()
        ->assertExactJson(['url' => 'https://billing.stripe.com/p/session/test_portal']);
    expect(stripe()->sent('post', '/v1/billing_portal/sessions')[0]['params'])->toBe([
        'customer' => $organization->refresh()->stripe_customer_id,
        'return_url' => 'https://console.example/extensions/purchased',
    ]);

    $this->postJson('/v1/instances/me/billing/portal', ['return_url' => 'https://elsewhere.example/x'])
        ->assertStatus(422)
        ->assertExactJson(['errors' => ["Return URLs must be on this instance's host (console.example) or its domain."]]);
    $this->postJson('/v1/instances/me/billing/portal')->assertStatus(422);
    expect(stripe()->sent('post', '/v1/billing_portal/sessions'))->toHaveCount(1);
});

it('emails a receipt for the first payment and each renewal', function () {
    [$subscription, $stripe] = runningSubscription();

    Mail::assertSent(SubscriptionMail::class, 1);
    Mail::assertSent(SubscriptionMail::class, function (SubscriptionMail $mail) use ($subscription) {
        $html = $mail->render();

        return $mail->kind === SubscriptionMail::RECEIPT
            && $mail->hasTo('buyer@globex.example')
            && $mail->envelope()->subject === "Your receipt for {$subscription->extension->name}"
            && str_contains($html, 'Thanks for subscribing to')
            && str_contains($html, '20.52 USD')
            && str_contains($html, '19.00 USD a month')
            && str_contains($html, 'https://pay.stripe.com/receipts/payment/')
            && str_contains($html, 'https://registry.example/account/billing/');
    });

    stripeWebhook('invoice.paid', stripeInvoice($stripe, [
        'id' => 'in_1QfLmTInvoice0002',
        'billing_reason' => 'subscription_cycle',
        'payments' => ['data' => [['payment' => ['payment_intent' => 'pi_3QfLmTSubPayment02']]]],
    ]))->assertOk();

    Mail::assertSent(SubscriptionMail::class, 2);
    Mail::assertSent(SubscriptionMail::class, fn (SubscriptionMail $mail) => $mail->kind === SubscriptionMail::RECEIPT && str_contains($mail->render(), 'has renewed'));
});

it('emails when a trial starts and before it ends', function () {
    [$checkout] = subscriptionCheckout(['trial_days' => 14]);
    $trialEnd = now()->addDays(14);
    $stripe = stripeSubscription($checkout, ['status' => 'trialing', 'trial_end' => $trialEnd->getTimestamp(), 'items' => ['data' => [['current_period_end' => $trialEnd->getTimestamp()]]]]);

    stripeWebhook('checkout.session.completed', subscriptionSession($checkout, $stripe, ['payment_status' => 'no_payment_required']))->assertOk();

    Mail::assertSent(SubscriptionMail::class, 1);
    Mail::assertSent(SubscriptionMail::class, function (SubscriptionMail $mail) use ($trialEnd) {
        $html = $mail->render();

        return $mail->kind === SubscriptionMail::STARTED
            && $mail->hasTo('buyer@globex.example')
            && str_contains($html, 'free trial')
            && str_contains($html, $trialEnd->format('j F Y'))
            && str_contains($html, '19.00 USD a month');
    });

    stripeWebhook('customer.subscription.trial_will_end', $stripe)->assertOk();
    Mail::assertSent(SubscriptionMail::class, fn (SubscriptionMail $mail) => $mail->kind === SubscriptionMail::TRIAL_ENDING && str_contains($mail->render(), 'ends soon'));

    // Not when the trial is already set to cancel.
    stripeWebhook('customer.subscription.updated', stripeSubscription($checkout, ['status' => 'trialing', 'trial_end' => $trialEnd->getTimestamp(), 'cancel_at_period_end' => true]))->assertOk();
    stripeWebhook('customer.subscription.trial_will_end', FakeStripeState::subscription($stripe['id']))->assertOk();
    Mail::assertSent(SubscriptionMail::class, fn (SubscriptionMail $mail) => $mail->kind === SubscriptionMail::TRIAL_ENDING, 1);
});

it('emails once when a renewal fails, and when the subscription ends', function () {
    [$subscription] = runningSubscription();
    $checkout = Checkout::sole();

    stripeSubscription($checkout, ['status' => 'past_due']);
    $failed = stripeFixture('invoice', ['id' => 'in_1QfLmTInvoice0002', 'status' => 'open', 'amount_paid' => 0]);
    stripeWebhook('invoice.payment_failed', $failed)->assertOk();
    stripeWebhook('invoice.payment_failed', array_replace($failed, ['attempt_count' => 2]))->assertOk();

    Mail::assertSent(SubscriptionMail::class, fn (SubscriptionMail $mail) => $mail->kind === SubscriptionMail::PAYMENT_FAILED, 1);
    Mail::assertSent(SubscriptionMail::class, fn (SubscriptionMail $mail) => $mail->kind === SubscriptionMail::PAYMENT_FAILED
        && str_contains($mail->render(), 'Update the card')
        && str_contains($mail->render(), 'https://registry.example/account/billing/'));

    stripeWebhook('customer.subscription.deleted', stripeSubscription($checkout, ['status' => 'canceled', 'ended_at' => now()->getTimestamp()]))->assertOk();
    Mail::assertSent(SubscriptionMail::class, fn (SubscriptionMail $mail) => $mail->kind === SubscriptionMail::ENDED
        && $mail->envelope()->subject === "Your subscription to {$subscription->extension->name} has ended"
        && str_contains($mail->render(), 'has ended'));
});

it('says why in the email when a subscription ends for a reason the buyer did not choose', function () {
    [$subscription] = runningSubscription();

    foreach (['publisher_payouts' => SubscriptionMail::CANCEL_SCHEDULED, 'unbillable' => SubscriptionMail::ENDED, 'refunded' => SubscriptionMail::ENDED, 'disputed' => SubscriptionMail::ENDED] as $reason => $kind) {
        $subscription->forceFill(['meta' => array_merge($subscription->meta, ['cancel_reason' => $reason])]);
        $html = (new SubscriptionMail($subscription, $kind))->render();

        expect($html)->toContain(match ($reason) {
            'publisher_payouts' => 'cannot take payments right now, so the subscription will not renew',
            'unbillable' => 'You were not charged',
            'refunded' => 'refunded in full',
            'disputed' => 'disputed with the card issuer',
        });
        if ($reason === 'publisher_payouts') {
            expect($html)->not->toContain('You can resume');
        }
    }

    $subscription->forceFill(['meta' => array_merge($subscription->meta, ['cancel_reason' => 'buyer'])]);
    expect((new SubscriptionMail($subscription, SubscriptionMail::CANCEL_SCHEDULED))->render())->toContain('You can resume');
});
