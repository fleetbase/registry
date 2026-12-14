import { useEffect, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import SiteLayout from '../../layouts/SiteLayout';
import AccountHeader from '../../components/account/AccountHeader';
import Dialog from '../../components/Dialog';
import Icon from '../../components/Icon';
import { StatusChip } from '../../components/Status';
import { useToast } from '../../components/Toasts';
import { EmptyState, Note } from '../../components/Ui';
import { api } from '../../lib/api';
import { money, planLabel, shortDate, toDate } from '../../lib/format';
import { purchaseStatus, subscriptionEnded, subscriptionStatus } from '../../lib/statuses';

/** How long the page waits for Stripe's webhook after the buyer returns, polling every 2 s. */
export const FINALIZE_TIMEOUT_MS = 60_000;

/**
 * An organization's billing: its subscriptions (cancel, resume, Stripe's portal for the card), what
 * it bought (who bought it, the amount, Stripe's receipt) and its licences with the instances
 * holding a seat. After a website checkout Stripe returns here with `?handoff=`, and the page
 * shows Finalizing until the webhook has created the purchase.
 */
export default function Billing({ organizations = [], organization, purchases = null, subscriptions = null, licences = [], checkout }) {
    return (
        <SiteLayout title={organization ? `${organization.name} · Billing` : 'Billing'}>
            <div className="wrap page">
                <div className="stack-lg">
                    <AccountHeader
                        title="Billing"
                        current="billing"
                        description="Extensions your organizations bought, their licences and receipts."
                        actions={organizations.length > 1 && <OrganizationPicker organizations={organizations} current={organization} />}
                    />
                    {!organization ? (
                        <EmptyState icon="card" title="No organization to show">
                            You are not a member of an organization yet.
                        </EmptyState>
                    ) : (
                        <>
                            {checkout && <Handoff organization={organization} checkout={checkout} />}
                            {subscriptions?.length > 0 && <Subscriptions organization={organization} subscriptions={subscriptions} />}
                            {purchases ? (
                                <Purchases purchases={purchases} />
                            ) : (
                                <Note tone="info">
                                    <span className="small">Purchases and receipts are for {organization.name}’s owners, admins and billing members.</span>
                                </Note>
                            )}
                            <Licences licences={licences} />
                        </>
                    )}
                </div>
            </div>
        </SiteLayout>
    );
}

/** Which organization's billing to show: a labelled dropdown beside the title, so it doesn't read as a second row of tabs. */
function OrganizationPicker({ organizations, current }) {
    return (
        <label className="row" style={{ gap: 8, flexWrap: 'nowrap' }}>
            <span className="small ink2">Organization</span>
            <select
                className="select select-sm"
                style={{ width: 'auto', maxWidth: 240 }}
                value={current?.slug ?? ''}
                onChange={(event) => router.visit(`/account/billing/${event.target.value}`)}
                data-organization-picker
            >
                {organizations.map((item) => (
                    <option key={item.id} value={item.slug}>
                        {item.name}
                    </option>
                ))}
            </select>
        </label>
    );
}

/** The checkout the buyer just returned from: Finalizing until the purchase lands. */
function Handoff({ organization, checkout: initial }) {
    const [checkout, setCheckout] = useState(initial);
    const [timedOut, setTimedOut] = useState(false);
    const cancelled = typeof window !== 'undefined' && new URLSearchParams(window.location.search).has('cancelled');

    useEffect(() => {
        setCheckout(initial);
    }, [initial]);

    useEffect(() => {
        if (checkout.status !== 'open' || cancelled) {
            return undefined;
        }
        const started = Date.now();
        const timer = window.setInterval(async () => {
            if (Date.now() - started > FINALIZE_TIMEOUT_MS) {
                window.clearInterval(timer);
                setTimedOut(true);
                return;
            }
            try {
                const next = await api.get(`purchases/${checkout.handoff}`);
                if (next.status !== 'open') {
                    window.clearInterval(timer);
                    setCheckout(next);
                    if (next.status === 'complete') {
                        router.reload({ only: ['purchases', 'subscriptions', 'licences'] });
                    }
                }
            } catch {
                // Keep polling; a blip should not end the wait.
            }
        }, 2000);
        return () => window.clearInterval(timer);
    }, [checkout.status, checkout.handoff, cancelled]);

    const name = checkout.extension?.name ?? 'the extension';
    const subscribing = checkout.mode === 'subscription';
    if (checkout.status === 'complete') {
        return (
            <Note tone="ok" icon="check" data-handoff="complete">
                <span className="small">
                    {organization.name} now {subscribing ? 'subscribes to' : 'holds a licence for'} {name}. Install it from your console’s Extensions page.
                </span>
            </Note>
        );
    }
    if (checkout.status === 'expired' || cancelled) {
        return (
            <Note tone="info" data-handoff="expired">
                <span className="small">
                    The checkout for {name} was not completed. {checkout.extension && <Link href={`/extensions/${checkout.extension.slug}`}>Try again</Link>}
                </span>
            </Note>
        );
    }
    return (
        <Note tone="info" icon="spinner" role="status" data-handoff="open">
            <span className="small">
                {timedOut
                    ? `Stripe has not confirmed the ${subscribing ? 'subscription to' : 'payment for'} ${name} yet. It appears here once it does; you can leave this page.`
                    : `Finalizing your ${subscribing ? 'subscription to' : 'purchase of'} ${name}…`}
            </span>
        </Note>
    );
}

/** The buyer can undo a cancellation they made themselves (here, in a console or in Stripe's portal), not one made for them. */
function resumable(subscription) {
    return !subscription.cancel_reason || subscription.cancel_reason === 'buyer';
}

/** What happens next to a subscription, in one line. */
export function subscriptionNext(subscription) {
    const end = shortDate(subscription.current_period_end);
    if (subscriptionEnded(subscription)) {
        const why =
            { refunded: ', refunded', disputed: ', payment disputed', unbillable: ', its publisher could not take payments', staff: ', by Fleetbase' }[subscription.cancel_reason] ?? '';
        return `Ended ${shortDate(subscription.ended_at ?? subscription.canceled_at)}${why}`;
    }
    if (subscription.cancel_at_period_end) {
        const why = {
            publisher_payouts: ': its publisher cannot take payments right now',
            listing: ': the extension is no longer sold',
            staff: ': cancelled by Fleetbase',
        }[subscription.cancel_reason];
        return `Ends ${end}${why ?? ', not renewing'}`;
    }
    if (subscription.status === 'past_due') {
        return 'Stripe is retrying the card. Update it to keep access.';
    }
    if (subscription.status === 'trialing') {
        return `First charge ${shortDate(subscription.trial_ends_at ?? subscription.current_period_end)}`;
    }
    return `Renews ${end}`;
}

/** The organization's subscriptions: cancel at the end of the paid period, undo that, and Stripe's portal for the card and invoices. */
function Subscriptions({ organization, subscriptions: initial }) {
    const toast = useToast();
    const [subscriptions, setSubscriptions] = useState(initial);
    const [cancelling, setCancelling] = useState(null);
    const [busy, setBusy] = useState(null);

    useEffect(() => {
        setSubscriptions(initial);
    }, [initial]);

    async function change(subscription, action) {
        setBusy(subscription.id);
        try {
            const next = await api.post(`organizations/${organization.slug}/billing/subscriptions/${subscription.id}/${action}`);
            setSubscriptions((list) => list.map((item) => (item.id === next.id ? next : item)));
            setCancelling(null);
            toast(
                action === 'cancel'
                    ? `${subscription.extension?.name ?? 'The subscription'} ends on ${shortDate(next.current_period_end)}.`
                    : `${subscription.extension?.name ?? 'The subscription'} renews as before.`
            );
            router.reload({ only: ['subscriptions', 'licences'] });
        } catch (e) {
            toast(e.message, { type: 'error' });
        } finally {
            setBusy(null);
        }
    }

    async function portal() {
        setBusy('portal');
        try {
            const { url } = await api.post(`organizations/${organization.slug}/billing/portal`);
            window.location.assign(url);
        } catch (e) {
            toast(e.message, { type: 'error' });
            setBusy(null);
        }
    }

    return (
        <section className="card" aria-labelledby="h-subscriptions" data-subscriptions>
            <div className="card-head row between wrapflex" style={{ gap: 8 }}>
                <h2 id="h-subscriptions" className="h3">
                    Subscriptions
                </h2>
                <button type="button" className="btn btn-sm" onClick={portal} disabled={busy === 'portal'} aria-busy={busy === 'portal' || undefined} data-portal>
                    {busy === 'portal' ? 'Opening Stripe…' : 'Card and invoices'}
                    <Icon name="external" size={14} />
                </button>
            </div>
            <div className="tbl-wrap">
                <table className="tbl">
                    <thead>
                        <tr>
                            <th scope="col">Extension</th>
                            <th scope="col">Plan</th>
                            <th scope="col">Status</th>
                            <th scope="col">Next</th>
                            <th scope="col">
                                <span className="sr-only">Actions</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {subscriptions.map((subscription) => {
                            const s = subscriptionStatus(subscription);
                            const ended = subscriptionEnded(subscription);
                            return (
                                <tr key={subscription.id} data-subscription={subscription.id}>
                                    <td>{subscription.extension ? <Link href={`/extensions/${subscription.extension.slug}`}>{subscription.extension.name}</Link> : 'Removed extension'}</td>
                                    <td className="num nowrap">{planLabel(subscription, subscription.currency)}</td>
                                    <td>
                                        <StatusChip tone={s.tone} icon={s.icon}>
                                            {s.label}
                                        </StatusChip>
                                    </td>
                                    <td className="small">{subscriptionNext(subscription)}</td>
                                    <td style={{ textAlign: 'right' }}>
                                        <span className="row" style={{ gap: 12, justifyContent: 'flex-end', flexWrap: 'nowrap' }}>
                                            {subscription.receipt_url && (
                                                <a href={subscription.receipt_url} target="_blank" rel="noreferrer" className="nowrap">
                                                    Receipt <Icon name="external" size={14} />
                                                </a>
                                            )}
                                            {ended ? (
                                                subscription.extension && <Link href={`/extensions/${subscription.extension.slug}`}>Subscribe again</Link>
                                            ) : subscription.cancel_at_period_end ? (
                                                resumable(subscription) && (
                                                    <button type="button" className="btn btn-sm" onClick={() => change(subscription, 'resume')} disabled={busy === subscription.id}>
                                                        Resume
                                                    </button>
                                                )
                                            ) : (
                                                <button type="button" className="btn btn-sm" onClick={() => setCancelling(subscription)} disabled={busy === subscription.id}>
                                                    Cancel
                                                </button>
                                            )}
                                        </span>
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>

            <Dialog
                open={Boolean(cancelling)}
                title={`Cancel the subscription to ${cancelling?.extension?.name ?? 'this extension'}?`}
                labelledBy="cancel-subscription-title"
                onClose={() => setCancelling(null)}
                footer={
                    <>
                        <button type="button" className="btn" onClick={() => setCancelling(null)}>
                            Keep subscription
                        </button>
                        <button type="button" className="btn btn-primary" onClick={() => change(cancelling, 'cancel')} disabled={busy === cancelling?.id} data-confirm-cancel>
                            {busy === cancelling?.id && <Icon name="spinner" spin />}
                            Cancel subscription
                        </button>
                    </>
                }
            >
                {cancelling && (
                    <ul className="stack ink2" style={{ margin: 0, paddingLeft: 18 }}>
                        <li>
                            {organization.name} keeps {cancelling.extension?.name ?? 'the extension'} until {shortDate(cancelling.current_period_end)}, and is not charged again.
                        </li>
                        <li>After that date its licence expires, and it can no longer be installed or updated from this registry.</li>
                        <li>You can resume the subscription any time before then.</li>
                    </ul>
                )}
            </Dialog>
        </section>
    );
}

function Purchases({ purchases }) {
    return (
        <section className="card" aria-labelledby="h-purchases" data-purchases>
            <div className="card-head">
                <h2 id="h-purchases" className="h3">
                    Purchases
                </h2>
            </div>
            {purchases.length === 0 ? (
                <div className="card-body">
                    <p className="small muted">
                        Nothing bought yet. Paid extensions are bought from their page or in your console. <Link href="/">Browse extensions</Link>
                    </p>
                </div>
            ) : (
                <div className="tbl-wrap">
                    <table className="tbl">
                        <thead>
                            <tr>
                                <th scope="col">Date</th>
                                <th scope="col">Extension</th>
                                <th scope="col">Bought by</th>
                                <th scope="col">Status</th>
                                <th scope="col" style={{ textAlign: 'right' }}>
                                    Amount
                                </th>
                                <th scope="col">Receipt</th>
                            </tr>
                        </thead>
                        <tbody>
                            {purchases.map((purchase) => {
                                const s = purchaseStatus(purchase.status);
                                return (
                                    <tr key={purchase.id} data-purchase={purchase.id}>
                                        <td className="nowrap">{shortDate(purchase.created_at)}</td>
                                        <td>{purchase.extension ? <Link href={`/extensions/${purchase.extension.slug}`}>{purchase.extension.name}</Link> : '—'}</td>
                                        <td>{purchase.bought_by?.name ?? (purchase.source === 'instance' ? 'From a console' : '—')}</td>
                                        <td>
                                            <StatusChip tone={s.tone} icon={s.icon}>
                                                {s.label}
                                            </StatusChip>
                                        </td>
                                        <td className="num" style={{ textAlign: 'right' }}>
                                            {money(purchase.amount_total, purchase.currency)}
                                            {purchase.amount_tax > 0 && <span className="xs muted"> incl. {money(purchase.amount_tax, purchase.currency)} tax</span>}
                                        </td>
                                        <td>
                                            {purchase.receipt_url ? (
                                                <a href={purchase.receipt_url} target="_blank" rel="noreferrer">
                                                    Receipt <Icon name="external" size={14} />
                                                </a>
                                            ) : (
                                                <span className="muted">—</span>
                                            )}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}

/** A licence past its expiry: a subscription that ended, or one whose payment has failed past the grace days. */
function expired(licence) {
    const expires = toDate(licence.expires_at);
    return Boolean(expires && expires.getTime() <= Date.now());
}

function Licences({ licences }) {
    return (
        <section className="card" aria-labelledby="h-licences" data-licences>
            <div className="card-head">
                <h2 id="h-licences" className="h3">
                    Licences
                </h2>
            </div>
            {licences.length === 0 ? (
                <div className="card-body">
                    <p className="small muted">No licences yet. Installing a free extension or buying a paid one adds one here.</p>
                </div>
            ) : (
                <ul className="col" style={{ listStyle: 'none', margin: 0, padding: 0 }}>
                    {licences.map((licence) => (
                        <li key={licence.id} className="card-body stack" style={{ borderTop: '1px solid var(--line)', gap: 8 }} data-licence={licence.id}>
                            <div className="row between wrapflex" style={{ gap: 8 }}>
                                <span className="h4">{licence.extension?.name ?? 'Removed extension'}</span>
                                <span className="row" style={{ gap: 8 }}>
                                    <StatusChip tone="idle">{licence.subscription ? 'Subscription' : licence.kind === 'paid' ? 'Paid' : 'Free'}</StatusChip>
                                    {licence.status === 'revoked' ? (
                                        <StatusChip tone="fail" icon="x">
                                            Revoked{licence.revoked_reason === 'refunded' ? ' (refunded)' : ''}
                                        </StatusChip>
                                    ) : expired(licence) ? (
                                        <StatusChip tone="idle" icon="minus">
                                            Expired {shortDate(licence.expires_at)}
                                        </StatusChip>
                                    ) : (
                                        <StatusChip tone="ok" icon="check">
                                            Active
                                        </StatusChip>
                                    )}
                                </span>
                            </div>
                            <span className="small ink2">
                                {licence.max_activations == null ? `${licence.seats_used ?? 0} instances, no limit` : `${licence.seats_used ?? 0} of ${licence.max_activations} instances`}
                            </span>
                            {licence.activations?.length > 0 && (
                                <ul className="col small" style={{ gap: 4, margin: 0, paddingLeft: 18 }}>
                                    {licence.activations.map((activation) => (
                                        <li key={activation.id}>
                                            {activation.instance?.name ?? 'Instance'}
                                            {activation.instance?.host && <span className="muted"> · {activation.instance.host}</span>}
                                            {activation.release && <span className="muted"> · v{activation.release}</span>}
                                            <span className="muted"> · since {shortDate(activation.activated_at)}</span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
