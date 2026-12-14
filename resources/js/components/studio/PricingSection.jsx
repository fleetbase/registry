import { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { Field, Note, Segmented } from '../Ui';
import { useToast } from '../Toasts';
import { api } from '../../lib/api';
import { money } from '../../lib/format';

/** Fleetbase's facilitator fee on a sale, as a fraction, when the page does not say. */
export const FEE = 0.1;

/** "29.50" → 2950 minor units, or null when it is not a positive amount. */
export function toMinor(value) {
    const text = String(value ?? '')
        .trim()
        .replace(/,/g, '');
    if (!/^\d+(\.\d{1,2})?$/.test(text)) {
        return null;
    }
    const minor = Math.round(Number(text) * 100);
    return minor > 0 ? minor : null;
}

/** The longest free trial a subscription can offer, in days. */
export const MAX_TRIAL_DAYS = 30;

/** "14" → 14, "" → 0, or null when it is not a whole number of days from 0 to `max`. */
export function toTrialDays(value, max = MAX_TRIAL_DAYS) {
    const text = String(value ?? '').trim();
    if (text === '') {
        return 0;
    }
    if (!/^\d+$/.test(text)) {
        return null;
    }
    const days = Number(text);
    return days <= max ? days : null;
}

const dollars = (minor) => (minor ? (minor / 100).toFixed(2) : '');
const planAmount = (price, interval) => (price.model === 'subscription' ? (price.plans?.find((plan) => plan.interval === interval)?.amount ?? null) : null);

/**
 * Pricing: Free, a one-time licence with an optional sale price, or a subscription with a
 * monthly price, a yearly price or both and an optional free trial. Saved on its own
 * (`PUT …/price`), which mirrors it to Stripe. Paid pricing needs the organization's Stripe
 * account (Studio → Payouts); the service answers 422 until then. The subscription option shows
 * when the registry sells subscriptions, or when the listing already is one.
 */
export default function PricingSection({ extension }) {
    const toast = useToast();
    const { commerce } = usePage().props;
    const fee = (commerce?.fee_bps ?? FEE * 10000) / 10000;
    const price = extension.price ?? { model: 'free', amount: 0, currency: 'USD' };
    const saved = ['one_time', 'subscription'].includes(price.model) ? price.model : 'free';
    const [model, setModel] = useState(saved);
    const [amount, setAmount] = useState(price.model === 'one_time' ? dollars(price.amount) : '');
    // Every listing is priced, sold and paid out in USD.
    const currency = 'USD';
    const [sale, setSale] = useState(dollars(price.sale_amount));
    const [onSale, setOnSale] = useState(Boolean(price.on_sale));
    const [monthly, setMonthly] = useState(dollars(planAmount(price, 'month')));
    const [yearly, setYearly] = useState(dollars(planAmount(price, 'year')));
    const [trial, setTrial] = useState(price.model === 'subscription' && price.trial_days ? String(price.trial_days) : '');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);

    const minor = toMinor(amount);
    const saleMinor = toMinor(sale);
    const monthlyMinor = toMinor(monthly);
    const yearlyMinor = toMinor(yearly);
    const trialDays = toTrialDays(trial);
    // The plans as the service takes them, monthly first; a field error names a plan by its place here.
    const plans = [
        ['month', monthlyMinor],
        ['year', yearlyMinor],
    ]
        .filter(([, value]) => value !== null)
        .map(([interval, value]) => ({ interval, amount: value }));
    const filled = (text, value) => text.trim() === '' || value !== null;

    const changed =
        model !== saved ||
        (model === 'one_time' &&
            (minor !== price.amount || currency !== price.currency || (saleMinor ?? null) !== (price.sale_amount ?? null) || (onSale && saleMinor !== null) !== Boolean(price.on_sale))) ||
        (model === 'subscription' && (monthlyMinor !== planAmount(price, 'month') || yearlyMinor !== planAmount(price, 'year') || trialDays !== (price.trial_days ?? 0)));
    const valid =
        model === 'free' ||
        (model === 'one_time' && minor !== null && (sale.trim() === '' || (saleMinor !== null && saleMinor < minor))) ||
        (model === 'subscription' && plans.length > 0 && filled(monthly, monthlyMinor) && filled(yearly, yearlyMinor) && trialDays !== null);
    const net = (value) => money(Math.round(value * (1 - fee)), currency);
    const percent = `${Math.round(fee * 1000) / 10}%`;
    const saving = monthlyMinor !== null && yearlyMinor !== null ? monthlyMinor * 12 - yearlyMinor : 0;

    function body() {
        if (model === 'subscription') {
            return { model, currency, plans, trial_days: trialDays };
        }
        return model === 'free' ? { model: 'free' } : { model, amount: minor, currency, sale_amount: saleMinor, on_sale: saleMinor !== null && onSale };
    }

    async function save() {
        setBusy(true);
        setError(null);
        try {
            await api.put(`/publisher/extensions/${extension.slug}/price`, body());
            router.reload({ only: ['extension'] });
            toast('Price saved.');
        } catch (e) {
            setError(e);
        } finally {
            setBusy(false);
        }
    }

    const options = [
        { value: 'free', label: 'Free' },
        { value: 'one_time', label: 'One-time licence' },
        ...(commerce?.subscriptions || saved === 'subscription' ? [{ value: 'subscription', label: 'Subscription' }] : []),
    ];
    const fieldError = (key) => error?.field?.(key) ?? null;
    // A refused model (subscriptions switched off) has no field of its own to sit under.
    const general = error ? (fieldError('model') ?? (Object.keys(error.fields ?? {}).length ? null : error.message)) : null;
    const planError = (interval) => {
        const index = plans.findIndex((plan) => plan.interval === interval);
        return (index < 0 ? null : (fieldError(`plans.${index}.amount`) ?? fieldError(`plans.${index}.interval`))) ?? null;
    };

    return (
        <section id="s-pricing" className="sd-sec card" aria-labelledby="h-price">
            <div className="card-head">
                <h2 id="h-price" className="h3">
                    Pricing
                </h2>
                <span className="small muted">Saved separately from the listing</span>
            </div>
            <div className="card-body stack">
                <Segmented
                    role="radio"
                    label="Pricing model"
                    value={model}
                    onChange={(value) => {
                        setModel(value);
                        setError(null);
                    }}
                    options={options}
                />
                {model === 'one_time' && (
                    <div className="grid2">
                        <Field
                            label="Price (USD)"
                            error={fieldError('amount') ?? fieldError('currency')}
                            help={
                                minor ? `You receive about ${net(minor)} per sale after Fleetbase’s ${percent} fee, plus any tax collected.` : 'The one-time price operators pay, before tax.'
                            }
                        >
                            {(id, aria) => (
                                <input
                                    id={id}
                                    {...aria}
                                    className="input num"
                                    inputMode="decimal"
                                    value={amount}
                                    onChange={(e) => setAmount(e.target.value)}
                                    placeholder="29.00"
                                    autoComplete="off"
                                />
                            )}
                        </Field>
                        <Field
                            label="Sale price"
                            optional
                            error={fieldError('sale_amount')}
                            help={saleMinor ? `Below the price. You receive about ${net(saleMinor)} per sale while it is on.` : 'Leave empty for no sale.'}
                        >
                            {(id, aria) => (
                                <input
                                    id={id}
                                    {...aria}
                                    className="input num"
                                    inputMode="decimal"
                                    value={sale}
                                    onChange={(e) => setSale(e.target.value)}
                                    placeholder="19.00"
                                    autoComplete="off"
                                />
                            )}
                        </Field>
                        <label className="row small" style={{ gap: 8, alignSelf: 'end', minHeight: 'var(--h-ctl)' }}>
                            <input type="checkbox" checked={onSale && saleMinor !== null} disabled={saleMinor === null} onChange={(e) => setOnSale(e.target.checked)} />
                            On sale now
                        </label>
                    </div>
                )}
                {model === 'subscription' && (
                    <div className="grid2" data-subscription>
                        <Field
                            label="Monthly price (USD)"
                            optional={yearlyMinor !== null}
                            error={planError('month') ?? (plans.length === 0 ? fieldError('plans') : null)}
                            help={
                                monthlyMinor
                                    ? `You receive about ${net(monthlyMinor)} a month per subscriber after Fleetbase’s ${percent} fee, plus any tax collected.`
                                    : 'What a subscriber pays each month, before tax. Set this, a yearly price, or both.'
                            }
                        >
                            {(id, aria) => (
                                <input
                                    id={id}
                                    {...aria}
                                    className="input num"
                                    inputMode="decimal"
                                    value={monthly}
                                    onChange={(e) => setMonthly(e.target.value)}
                                    placeholder="19.00"
                                    autoComplete="off"
                                />
                            )}
                        </Field>
                        <Field
                            label="Yearly price (USD)"
                            optional={monthlyMinor !== null}
                            error={planError('year')}
                            help={
                                yearlyMinor
                                    ? `You receive about ${net(yearlyMinor)} a year per subscriber.${saving > 0 ? ` Subscribers save ${money(saving, currency)} a year against monthly.` : ''}`
                                    : 'What a subscriber pays once a year, before tax.'
                            }
                        >
                            {(id, aria) => (
                                <input
                                    id={id}
                                    {...aria}
                                    className="input num"
                                    inputMode="decimal"
                                    value={yearly}
                                    onChange={(e) => setYearly(e.target.value)}
                                    placeholder="190.00"
                                    autoComplete="off"
                                />
                            )}
                        </Field>
                        <Field
                            label="Free trial (days)"
                            optional
                            error={fieldError('trial_days') ?? (trialDays === null ? `A free trial lasts ${MAX_TRIAL_DAYS} days at most.` : null)}
                            help={
                                trialDays
                                    ? `New subscribers are first charged after ${trialDays} ${trialDays === 1 ? 'day' : 'days'}.`
                                    : `Up to ${MAX_TRIAL_DAYS} days. Leave empty for no trial.`
                            }
                        >
                            {(id, aria) => (
                                <input
                                    id={id}
                                    {...aria}
                                    className="input num"
                                    inputMode="numeric"
                                    value={trial}
                                    onChange={(e) => setTrial(e.target.value)}
                                    placeholder="14"
                                    autoComplete="off"
                                />
                            )}
                        </Field>
                    </div>
                )}
                {general ? (
                    <Note tone="you" role="alert" data-price-error>
                        <span className="small">{general}</span>
                    </Note>
                ) : (
                    <Note tone="info">
                        <span className="small">
                            Charging for an extension needs payouts set up for {extension.organization?.name ?? 'your organization'}
                            {extension.organization?.slug && (
                                <>
                                    {' '}
                                    (<Link href={`/studio/payouts/${extension.organization.slug}`}>Payouts</Link>)
                                </>
                            )}
                            . Changing the price model or amount of a published extension sends its next release to review; a sale does not.
                        </span>
                    </Note>
                )}
                <div className="row" style={{ justifyContent: 'flex-end' }}>
                    <button type="button" className="btn btn-primary" onClick={save} disabled={!changed || !valid || busy} aria-busy={busy || undefined}>
                        {busy ? 'Saving…' : 'Save price'}
                    </button>
                </div>
            </div>
        </section>
    );
}
