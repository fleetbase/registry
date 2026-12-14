import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const { router, page, api } = vi.hoisted(() => ({
    router: { reload: vi.fn() },
    page: { props: {} },
    api: { put: vi.fn() },
}));

vi.mock('@inertiajs/react', () => ({
    router,
    usePage: () => page,
    Head: () => null,
    Link: ({ href, children, ...rest }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
}));
vi.mock('../../layouts/SiteLayout', () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock('../../lib/api', async () => {
    const actual = await vi.importActual('../../lib/api');
    return { ApiError: actual.ApiError, api };
});

import PricingSection, { toTrialDays } from './PricingSection';
import ExtensionShow from '../../pages/Extension/Show';
import { ApiError } from '../../lib/api';
import { isSubscription, priceLabel, priceTerms } from '../../lib/format';

const subscription = {
    model: 'subscription',
    amount: 1900,
    effective_amount: 1900,
    currency: 'USD',
    on_sale: false,
    sale_amount: null,
    interval: 'month',
    plans: [
        { interval: 'month', amount: 1900 },
        { interval: 'year', amount: 19000 },
    ],
    trial_days: 14,
};
const listing = (price = { model: 'free', amount: 0, currency: 'USD' }) => ({
    slug: 'route-optimizer',
    name: 'Route Optimizer',
    organization: { slug: 'acme', name: 'Acme Fleet Tools' },
    price,
});
const models = () =>
    within(screen.getByRole('radiogroup', { name: 'Pricing model' }))
        .getAllByRole('radio')
        .map((option) => option.textContent);

beforeEach(() => {
    vi.clearAllMocks();
    page.props = { auth: { account: null }, registry: { url: 'https://registry.test', host: 'registry.test' }, commerce: { fee_bps: 1000, enabled: true, subscriptions: true } };
});

describe('price labels', () => {
    it('show a subscription with its billing period', () => {
        expect(priceLabel(subscription)).toBe('$19/mo');
        expect(priceLabel({ ...subscription, amount: 19000, interval: 'year', plans: [{ interval: 'year', amount: 19000 }] })).toBe('$190/yr');
        expect(priceTerms(subscription)).toBe('$19/mo or $190/yr subscription');
        expect(isSubscription(subscription)).toBe(true);
    });

    it('leave one-time and free prices as they were', () => {
        const oneTime = { model: 'one_time', amount: 4900, effective_amount: 2900, currency: 'USD' };
        expect(priceLabel(oneTime)).toBe('$29');
        expect(priceTerms(oneTime)).toBe('$29 one-time');
        expect(priceTerms({ model: 'free', amount: 0 })).toBe('Free');
        expect(isSubscription(oneTime)).toBe(false);
    });
});

describe('trial days', () => {
    it('reads a whole number of days up to the limit', () => {
        expect(toTrialDays('')).toBe(0);
        expect(toTrialDays(' 14 ')).toBe(14);
        expect(toTrialDays('30')).toBe(30);
        expect(toTrialDays('31')).toBeNull();
        expect(toTrialDays('7.5')).toBeNull();
        expect(toTrialDays('-1')).toBeNull();
    });
});

describe('Studio pricing', () => {
    it('offers subscriptions only when the registry sells them', () => {
        page.props.commerce.subscriptions = false;
        const { unmount } = render(<PricingSection extension={listing()} />);
        expect(models()).toEqual(['Free', 'One-time licence']);
        unmount();

        page.props.commerce.subscriptions = true;
        render(<PricingSection extension={listing()} />);
        expect(models()).toEqual(['Free', 'One-time licence', 'Subscription']);
    });

    it('saves a monthly and a yearly plan with a trial', async () => {
        const user = userEvent.setup();
        api.put.mockResolvedValue({});
        render(<PricingSection extension={listing()} />);

        await user.click(screen.getByRole('radio', { name: 'Subscription' }));
        const save = screen.getByRole('button', { name: 'Save price' });
        expect(save).toBeDisabled();

        await user.type(screen.getByLabelText(/Monthly price/), '19');
        await user.type(screen.getByLabelText(/Yearly price/), '190');
        await user.type(screen.getByLabelText(/Free trial/), '14');
        expect(screen.getByText(/You receive about \$17.10 a month per subscriber/)).toBeInTheDocument();
        expect(screen.getByText(/Subscribers save \$38 a year against monthly/)).toBeInTheDocument();
        await user.click(save);

        expect(api.put).toHaveBeenCalledWith('/publisher/extensions/route-optimizer/price', {
            model: 'subscription',
            currency: 'USD',
            plans: [
                { interval: 'month', amount: 1900 },
                { interval: 'year', amount: 19000 },
            ],
            trial_days: 14,
        });
        expect(router.reload).toHaveBeenCalledWith({ only: ['extension'] });
    });

    it('saves a yearly plan on its own, and refuses a trial that is too long', async () => {
        const user = userEvent.setup();
        api.put.mockResolvedValue({});
        render(<PricingSection extension={listing()} />);

        await user.click(screen.getByRole('radio', { name: 'Subscription' }));
        await user.type(screen.getByLabelText(/Yearly price/), '190');
        await user.type(screen.getByLabelText(/Free trial/), '45');
        expect(screen.getByText('A free trial lasts 30 days at most.')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Save price' })).toBeDisabled();

        await user.clear(screen.getByLabelText(/Free trial/));
        await user.click(screen.getByRole('button', { name: 'Save price' }));
        expect(api.put).toHaveBeenCalledWith('/publisher/extensions/route-optimizer/price', {
            model: 'subscription',
            currency: 'USD',
            plans: [{ interval: 'year', amount: 19000 }],
            trial_days: 0,
        });
    });

    it('opens a subscription listing with its plans, and saves only after a change', async () => {
        const user = userEvent.setup();
        api.put.mockResolvedValue({});
        // The option stays for a listing that is already a subscription, whatever the switch says.
        page.props.commerce.subscriptions = false;
        render(<PricingSection extension={listing(subscription)} />);

        expect(models()).toEqual(['Free', 'One-time licence', 'Subscription']);
        expect(screen.getByLabelText(/Monthly price/)).toHaveValue('19.00');
        expect(screen.getByLabelText(/Yearly price/)).toHaveValue('190.00');
        expect(screen.getByLabelText(/Free trial/)).toHaveValue('14');
        expect(screen.getByRole('button', { name: 'Save price' })).toBeDisabled();

        await user.clear(screen.getByLabelText(/Yearly price/));
        await user.click(screen.getByRole('button', { name: 'Save price' }));
        expect(api.put).toHaveBeenCalledWith('/publisher/extensions/route-optimizer/price', {
            model: 'subscription',
            currency: 'USD',
            plans: [{ interval: 'month', amount: 1900 }],
            trial_days: 14,
        });
    });

    it('shows why the service refused a plan or the model', async () => {
        const user = userEvent.setup();
        render(<PricingSection extension={listing()} />);
        await user.click(screen.getByRole('radio', { name: 'Subscription' }));
        await user.type(screen.getByLabelText(/Yearly price/), '190');

        api.put.mockRejectedValueOnce(
            new ApiError(422, { errors: ['The plans.0.amount field must not be greater than 10000000.'], fields: { 'plans.0.amount': ['That price is too high.'] } })
        );
        await user.click(screen.getByRole('button', { name: 'Save price' }));
        expect(await screen.findByText('That price is too high.')).toBeInTheDocument();

        api.put.mockRejectedValueOnce(
            new ApiError(422, { errors: ['Subscriptions are not available on this registry yet.'], fields: { model: ['Subscriptions are not available on this registry yet.'] } })
        );
        await user.click(screen.getByRole('button', { name: 'Save price' }));
        expect(await screen.findByRole('alert')).toHaveTextContent('Subscriptions are not available on this registry yet.');
    });
});

describe('a subscription on the extension page', () => {
    const extension = { ...listing(subscription), id: 'ext_1', hosting: 'cloud', publisher: { id: 'org_pub', slug: 'acme', name: 'Acme Fleet Tools' }, packages: {}, screenshots: [] };

    it('shows both plans and the trial, and asks visitors to sign in to subscribe', () => {
        const { container } = render(<ExtensionShow extension={extension} releases={[]} compatibility={null} />);

        expect(screen.getByText('Subscription, up to 5 instances')).toBeInTheDocument();
        expect(screen.getByText('$19/mo')).toBeInTheDocument();
        expect(container.querySelector('[data-plans]')).toHaveTextContent('or $190/yr · 14-day free trial');
        expect(container.querySelector('[data-subscribe-soon]')).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Sign in to subscribe' })).toHaveAttribute('href', '/sign-in');
        expect(screen.queryByRole('link', { name: 'Sign in to buy' })).not.toBeInTheDocument();
        expect(screen.getByText(/choose Subscribe and pay with Stripe/)).toBeInTheDocument();
    });

    it('says subscribing is not open while the registry has it switched off', () => {
        page.props.commerce.subscriptions = false;
        const { container } = render(<ExtensionShow extension={extension} releases={[]} compatibility={null} />);

        expect(container.querySelector('[data-subscribe-soon]')).toHaveTextContent('Subscribing is not open on this registry yet.');
        expect(screen.queryByRole('link', { name: /Sign in to/ })).not.toBeInTheDocument();
    });
});
