import { act, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { router } from '@inertiajs/react';
import Payouts, { scheduleLabel } from '../../pages/Studio/Payouts';
import Billing, { subscriptionNext } from '../../pages/Account/Billing';
import { BuyPanel } from '../../pages/Extension/Show';
import { api, ApiError } from '../../lib/api';

let page;

vi.mock('@inertiajs/react', () => ({
    usePage: () => page,
    router: { reload: vi.fn(), get: vi.fn() },
    Link: ({ href, children, ...rest }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    Head: () => null,
}));

vi.mock('../../layouts/SiteLayout', async () => {
    const { ToastProvider } = await import('../Toasts');
    return { default: ({ children }) => <ToastProvider>{children}</ToastProvider> };
});

vi.mock('../../lib/api', async () => {
    const actual = await vi.importActual('../../lib/api');
    return { ApiError: actual.ApiError, api: { get: vi.fn(), post: vi.fn() } };
});

// Connect.js loads from Stripe in the browser; the pages only need to know which component mounts.
vi.mock('./ConnectEmbed', () => ({ default: ({ component }) => <div data-testid={`connect-${component}`} /> }));

const acme = { id: 'org_acme', slug: 'acme', name: 'Acme Fleet Tools', role: 'owner', is_personal: false };

beforeEach(() => {
    vi.clearAllMocks();
    page = { url: '/', props: { auth: { account: null }, commerce: { fee_bps: 1000, enabled: true } } };
});

afterEach(() => vi.useRealTimers());

describe('Payouts', () => {
    const stripe = { configured: true, publishable_key: 'pk_test' };
    const transactions = {
        data: [
            {
                id: 'pur_1',
                extension: { name: 'Route Optimizer' },
                customer: { name: 'Globex' },
                gross: 5292,
                fee: 490,
                net: 4802,
                currency: 'USD',
                status: 'paid',
                created_at: '2026-10-20T12:00:00Z',
            },
            {
                id: 'pur_2',
                extension: { name: 'Route Optimizer' },
                customer: { name: 'Initech' },
                gross: 4900,
                fee: 490,
                net: 4410,
                currency: 'USD',
                status: 'refunded',
                created_at: '2026-10-19T12:00:00Z',
            },
        ],
        totals: [{ currency: 'USD', count: 2, gross: 10192, fee: 980, net: 9212 }],
        meta: { current_page: 1, last_page: 1, total: 2 },
    };

    it('describes payout schedules', () => {
        expect(scheduleLabel({ interval: 'weekly', weekly_anchor: 'friday', delay_days: 2 })).toBe('Weekly on Friday, 2 days after payment');
        expect(scheduleLabel({ interval: 'manual' })).toBe('Manual');
        expect(scheduleLabel(null)).toBeNull();
    });

    it('lets an owner set up payouts and reloads the account', async () => {
        const user = userEvent.setup();
        api.post.mockResolvedValue({ connected: true });
        render(<Payouts organizations={[acme]} organization={acme} payouts={{ connect: { connected: false } }} transactions={{ data: [], totals: [], meta: null }} stripe={stripe} />);

        expect(screen.getByText('Not set up')).toBeInTheDocument();
        const button = screen.getByRole('button', { name: 'Set up payouts' });
        await user.selectOptions(screen.getByRole('combobox', { name: /Country of/ }), '');
        expect(button).toBeDisabled();
        await user.selectOptions(screen.getByRole('combobox', { name: /Country of/ }), 'US');
        await user.click(button);

        expect(api.post).toHaveBeenCalledWith('organizations/acme/stripe/account', { country: 'US' });
        expect(router.reload).toHaveBeenCalledWith({ only: ['payouts'] });
        expect(screen.getByText(/No sales yet/)).toBeInTheDocument();
    });

    it('skips the country choice when the registry fixes one', async () => {
        const user = userEvent.setup();
        api.post.mockResolvedValue({ connected: true });
        render(
            <Payouts
                organizations={[acme]}
                organization={acme}
                payouts={{ connect: { connected: false } }}
                transactions={{ data: [], totals: [], meta: null }}
                stripe={{ ...stripe, connect_country: 'GB' }}
            />
        );

        expect(screen.queryByRole('combobox', { name: /Country of/ })).not.toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Set up payouts' }));
        expect(api.post).toHaveBeenCalledWith('organizations/acme/stripe/account', {});
    });

    it('shows onboarding until Stripe enables payouts, and only to owners and admins', () => {
        const connect = { connected: true, payout_status: 'restricted', requirements_due: ['external_account'] };
        const { rerender } = render(<Payouts organizations={[acme]} organization={acme} payouts={{ connect }} transactions={transactions} stripe={stripe} />);
        expect(screen.getByTestId('connect-account-onboarding')).toBeInTheDocument();
        expect(screen.getByText('Stripe still needs 1 item.')).toBeInTheDocument();

        const billing = { ...acme, role: 'billing' };
        rerender(<Payouts organizations={[billing]} organization={billing} payouts={{ connect }} transactions={transactions} stripe={stripe} />);
        expect(screen.queryByTestId('connect-account-onboarding')).not.toBeInTheDocument();
        expect(screen.getByText('An owner or admin of Acme Fleet Tools finishes this.')).toBeInTheDocument();
    });

    it('shows the balance, schedule and sales with fee, net and totals', async () => {
        const user = userEvent.setup();
        const payouts = {
            connect: { connected: true, payout_status: 'enabled', default_currency: 'USD' },
            balance: { available: [{ amount: 12880, currency: 'USD' }], pending: [{ amount: 4410, currency: 'USD' }], in_transit: [] },
            schedule: { interval: 'daily', delay_days: 2 },
        };
        render(<Payouts organizations={[acme]} organization={acme} payouts={payouts} transactions={transactions} filters={{ status: 'paid' }} stripe={stripe} />);

        expect(screen.getByText('Payouts on')).toBeInTheDocument();
        const balance = screen.getByRole('region', { name: 'Balance' });
        expect(within(balance).getByText('$128.80')).toBeInTheDocument();
        expect(within(balance).getByText('$44.10')).toBeInTheDocument();
        expect(within(balance).getByText('Daily, 2 days after payment')).toBeInTheDocument();

        const rows = screen.getAllByRole('row');
        expect(within(rows[1]).getByText('Globex')).toBeInTheDocument();
        expect(within(rows[1]).getByText('−$4.90')).toBeInTheDocument();
        expect(within(rows[1]).getByText('$48.02')).toBeInTheDocument();
        expect(within(rows[2]).getByText('Refunded')).toBeInTheDocument();
        expect(screen.getByText('Total, 2 sales not refunded (USD)')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'CSV' })).toHaveAttribute('href', '/v1/organizations/acme/payouts/transactions.csv?status=paid');

        await user.click(screen.getByRole('button', { name: 'Bank account, tax and payout schedule' }));
        expect(screen.getByTestId('connect-account-management')).toBeInTheDocument();
        expect(screen.getByTestId('connect-tax-registrations')).toBeInTheDocument();
    });

    it('lists subscribers per extension with what they bring in each month', () => {
        const payouts = {
            connect: { connected: true, payout_status: 'enabled', default_currency: 'USD' },
            balance: { available: [], pending: [], in_transit: [] },
            subscribers: [{ extension: { id: 'ext_1', slug: 'route-optimizer', name: 'Route Optimizer' }, currency: 'USD', subscribers: 3, trialing: 1, past_due: 0, ending: 1, mrr: 3483 }],
        };
        const { container, rerender } = render(<Payouts organizations={[acme]} organization={acme} payouts={payouts} transactions={transactions} stripe={stripe} />);

        const row = within(container.querySelector('[data-subscribers-of="route-optimizer"]'));
        expect(row.getByText('Route Optimizer')).toBeInTheDocument();
        expect(row.getByText('3')).toBeInTheDocument();
        expect(row.getByText('$34.83/mo')).toBeInTheDocument();

        rerender(<Payouts organizations={[acme]} organization={acme} payouts={{ ...payouts, subscribers: [] }} transactions={transactions} stripe={stripe} />);
        expect(container.querySelector('[data-subscribers]')).not.toBeInTheDocument();
    });

    it('says when payments are not set up on the registry', () => {
        render(<Payouts organizations={[acme]} organization={acme} payouts={null} transactions={null} stripe={{ configured: false }} />);
        expect(screen.getByText(/Payments are not set up on this registry yet/)).toBeInTheDocument();
    });
});

describe('Billing', () => {
    const purchase = {
        id: 'pur_1',
        extension: { slug: 'route-optimizer', name: 'Route Optimizer' },
        bought_by: { name: 'Hank Scorpio' },
        amount_total: 5292,
        amount_tax: 392,
        currency: 'USD',
        status: 'paid',
        receipt_url: 'https://pay.stripe.com/receipts/x',
        created_at: '2026-10-20T12:00:00Z',
    };
    const licence = {
        id: 'lic_1',
        extension: { name: 'Route Optimizer' },
        kind: 'paid',
        status: 'active',
        max_activations: 5,
        seats_used: 1,
        activations: [{ id: 'a1', instance: { name: 'Depot', host: 'fleet.globex.example' }, release: '1.2.0', activated_at: '2026-10-21T08:00:00Z' }],
    };

    it('lists purchases with receipts and licences with their instances', () => {
        render(<Billing organizations={[acme]} organization={acme} purchases={[purchase]} licences={[licence]} />);

        expect(screen.getByRole('link', { name: /Receipt/ })).toHaveAttribute('href', 'https://pay.stripe.com/receipts/x');
        expect(screen.getByText('Hank Scorpio')).toBeInTheDocument();
        expect(screen.getByText(/incl\. \$3\.92 tax/)).toBeInTheDocument();
        expect(screen.getByText('1 of 5 instances')).toBeInTheDocument();
        expect(screen.getByText(/Depot/)).toBeInTheDocument();
        expect(screen.getByText(/v1\.2\.0/)).toBeInTheDocument();
    });

    it('shows members their licences but not the purchases', () => {
        const member = { ...acme, role: 'member' };
        render(<Billing organizations={[member]} organization={member} purchases={null} licences={[licence]} />);

        expect(screen.getByText('Purchases and receipts are for Acme Fleet Tools’s owners, admins and billing members.')).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Receipt/ })).not.toBeInTheDocument();
        expect(screen.getByText('1 of 5 instances')).toBeInTheDocument();
    });

    it('shows Finalizing and polls the hand-off until the purchase lands', async () => {
        vi.useFakeTimers();
        const checkout = { handoff: 'chk_1', status: 'open', extension: { slug: 'route-optimizer', name: 'Route Optimizer' } };
        api.get.mockResolvedValueOnce({ ...checkout }).mockResolvedValueOnce({ ...checkout, status: 'complete' });
        render(<Billing organizations={[acme]} organization={acme} purchases={[]} licences={[]} checkout={checkout} />);

        expect(screen.getByText('Finalizing your purchase of Route Optimizer…')).toBeInTheDocument();
        await act(async () => vi.advanceTimersByTimeAsync(2000));
        expect(api.get).toHaveBeenCalledWith('purchases/chk_1');
        expect(router.reload).not.toHaveBeenCalled();

        await act(async () => vi.advanceTimersByTimeAsync(2000));
        expect(screen.getByText(/Acme Fleet Tools now holds a licence for Route Optimizer/)).toBeInTheDocument();
        expect(router.reload).toHaveBeenCalledWith({ only: ['purchases', 'subscriptions', 'licences'] });
    });
});

describe('Subscriptions on the billing page', () => {
    const subscription = {
        id: 'sub_1',
        extension: { slug: 'route-optimizer', name: 'Route Optimizer' },
        status: 'active',
        interval: 'month',
        amount: 1900,
        currency: 'USD',
        cancel_at_period_end: false,
        cancel_reason: null,
        current_period_end: '2027-01-03T12:00:00Z',
        trial_ends_at: null,
        ended_at: null,
        receipt_url: 'https://pay.stripe.com/receipts/sub',
    };
    const row = (id = 'sub_1') => within(document.querySelector(`[data-subscription="${id}"]`));

    it('lists them with the plan, what happens next and the latest receipt', () => {
        const trial = { ...subscription, id: 'sub_2', status: 'trialing', trial_ends_at: '2026-12-17T12:00:00Z', receipt_url: null };
        const late = { ...subscription, id: 'sub_3', status: 'past_due' };
        const ended = { ...subscription, id: 'sub_4', status: 'canceled', ended_at: '2026-11-30T12:00:00Z', cancel_reason: 'refunded' };
        render(<Billing organizations={[acme]} organization={acme} purchases={[]} subscriptions={[subscription, trial, late, ended]} licences={[]} />);

        expect(row().getByRole('link', { name: 'Route Optimizer' })).toHaveAttribute('href', '/extensions/route-optimizer');
        expect(row().getByText('$19/mo')).toBeInTheDocument();
        expect(row().getByText('Active')).toBeInTheDocument();
        expect(row().getByText('Renews 3 Jan 2027')).toBeInTheDocument();
        expect(row().getByRole('link', { name: /Receipt/ })).toHaveAttribute('href', 'https://pay.stripe.com/receipts/sub');
        expect(row('sub_2').getByText('Free trial')).toBeInTheDocument();
        expect(row('sub_2').getByText('First charge 17 Dec 2026')).toBeInTheDocument();
        expect(row('sub_3').getByText('Payment failed')).toBeInTheDocument();
        expect(row('sub_3').getByText('Stripe is retrying the card. Update it to keep access.')).toBeInTheDocument();
        expect(row('sub_4').getByText('Ended')).toBeInTheDocument();
        expect(row('sub_4').getByText('Ended 30 Nov 2026, refunded')).toBeInTheDocument();
        expect(row('sub_4').getByRole('link', { name: 'Subscribe again' })).toHaveAttribute('href', '/extensions/route-optimizer');
        expect(row('sub_4').queryByRole('button')).not.toBeInTheDocument();
    });

    it('leaves the section out for members and when there is nothing to show', () => {
        const { container, rerender } = render(<Billing organizations={[acme]} organization={acme} purchases={[]} subscriptions={[]} licences={[]} />);
        expect(container.querySelector('[data-subscriptions]')).not.toBeInTheDocument();

        rerender(<Billing organizations={[acme]} organization={acme} purchases={null} subscriptions={null} licences={[]} />);
        expect(container.querySelector('[data-subscriptions]')).not.toBeInTheDocument();
    });

    it('cancels after a confirmation that names the date, then offers Resume', async () => {
        const user = userEvent.setup();
        api.post.mockResolvedValueOnce({ ...subscription, cancel_at_period_end: true, cancel_reason: 'buyer' }).mockResolvedValueOnce(subscription);
        render(<Billing organizations={[acme]} organization={acme} purchases={[]} subscriptions={[subscription]} licences={[]} />);

        await user.click(row().getByRole('button', { name: 'Cancel' }));
        const dialog = within(screen.getByRole('dialog', { name: 'Cancel the subscription to Route Optimizer?' }));
        expect(dialog.getByText(/Acme Fleet Tools keeps Route Optimizer until 3 Jan 2027, and is not charged again/)).toBeInTheDocument();
        expect(api.post).not.toHaveBeenCalled();

        await user.click(dialog.getByRole('button', { name: 'Cancel subscription' }));
        expect(api.post).toHaveBeenCalledWith('organizations/acme/billing/subscriptions/sub_1/cancel');
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        expect(row().getByText('Ending')).toBeInTheDocument();
        expect(row().getByText('Ends 3 Jan 2027, not renewing')).toBeInTheDocument();
        expect(router.reload).toHaveBeenCalledWith({ only: ['subscriptions', 'licences'] });

        await user.click(row().getByRole('button', { name: 'Resume' }));
        expect(api.post).toHaveBeenLastCalledWith('organizations/acme/billing/subscriptions/sub_1/resume');
        expect(row().getByText('Renews 3 Jan 2027')).toBeInTheDocument();
        expect(row().getByRole('button', { name: 'Cancel' })).toBeInTheDocument();
    });

    it('keeps the dialog open and says why when the registry refuses', async () => {
        const user = userEvent.setup();
        api.post.mockRejectedValue(new ApiError(409, { errors: ['This subscription has already ended.'] }));
        render(<Billing organizations={[acme]} organization={acme} purchases={[]} subscriptions={[subscription]} licences={[]} />);

        await user.click(row().getByRole('button', { name: 'Cancel' }));
        await user.click(screen.getByRole('button', { name: 'Cancel subscription' }));
        expect(await screen.findByText('This subscription has already ended.')).toBeInTheDocument();
        expect(screen.getByRole('dialog')).toBeInTheDocument();
        expect(row().getByText('Active')).toBeInTheDocument();
    });

    it('offers no Resume when the publisher cannot be paid', () => {
        render(
            <Billing
                organizations={[acme]}
                organization={acme}
                purchases={[]}
                subscriptions={[{ ...subscription, cancel_at_period_end: true, cancel_reason: 'publisher_payouts' }]}
                licences={[]}
            />
        );

        expect(row().getByText('Ends 3 Jan 2027: its publisher cannot take payments right now')).toBeInTheDocument();
        expect(row().queryByRole('button')).not.toBeInTheDocument();
    });

    it('offers no Resume when the listing is no longer sold or Fleetbase cancelled', () => {
        const ending = { ...subscription, cancel_at_period_end: true };
        render(
            <Billing
                organizations={[acme]}
                organization={acme}
                purchases={[]}
                subscriptions={[
                    { ...ending, cancel_reason: 'listing' },
                    { ...ending, id: 'sub_2', cancel_reason: 'staff' },
                    { ...ending, id: 'sub_3', cancel_reason: null },
                ]}
                licences={[]}
            />
        );

        expect(row().getByText('Ends 3 Jan 2027: the extension is no longer sold')).toBeInTheDocument();
        expect(row().queryByRole('button')).not.toBeInTheDocument();
        expect(row('sub_2').getByText('Ends 3 Jan 2027: cancelled by Fleetbase')).toBeInTheDocument();
        expect(row('sub_2').queryByRole('button')).not.toBeInTheDocument();
        // Cancelled in Stripe's portal: no reason recorded, and the buyer can undo it.
        expect(row('sub_3').getByRole('button', { name: 'Resume' })).toBeInTheDocument();
    });

    it('opens Stripe’s portal for the card and invoices', async () => {
        const user = userEvent.setup();
        const assign = vi.fn();
        vi.stubGlobal('location', { ...window.location, assign });
        api.post.mockResolvedValue({ url: 'https://billing.stripe.com/p/session/test_1' });
        render(<Billing organizations={[acme]} organization={acme} purchases={[]} subscriptions={[subscription]} licences={[]} />);

        await user.click(screen.getByRole('button', { name: /Card and invoices/ }));
        expect(api.post).toHaveBeenCalledWith('organizations/acme/billing/portal');
        expect(assign).toHaveBeenCalledWith('https://billing.stripe.com/p/session/test_1');
        vi.unstubAllGlobals();
    });

    it('says what a subscription checkout is waiting for, and reloads the subscriptions when it lands', async () => {
        vi.useFakeTimers();
        const checkout = { handoff: 'chk_2', status: 'open', mode: 'subscription', extension: { slug: 'route-optimizer', name: 'Route Optimizer' } };
        api.get.mockResolvedValueOnce({ ...checkout, status: 'complete' });
        render(<Billing organizations={[acme]} organization={acme} purchases={[]} subscriptions={[]} licences={[]} checkout={checkout} />);

        expect(screen.getByText('Finalizing your subscription to Route Optimizer…')).toBeInTheDocument();
        await act(async () => vi.advanceTimersByTimeAsync(2000));
        expect(screen.getByText(/Acme Fleet Tools now subscribes to Route Optimizer/)).toBeInTheDocument();
        expect(router.reload).toHaveBeenCalledWith({ only: ['purchases', 'subscriptions', 'licences'] });
    });

    it('marks a subscribed licence, and one that has expired', () => {
        const licence = {
            id: 'lic_1',
            extension: { name: 'Route Optimizer' },
            kind: 'paid',
            status: 'active',
            max_activations: 5,
            seats_used: 0,
            subscription: { id: 'sub_1', status: 'active' },
        };
        const { container } = render(
            <Billing
                organizations={[acme]}
                organization={acme}
                purchases={[]}
                subscriptions={[]}
                licences={[
                    { ...licence, expires_at: '2999-01-06T12:00:00Z' },
                    { ...licence, id: 'lic_2', expires_at: '2026-01-06T12:00:00Z', subscription: { id: 'sub_2', status: 'canceled' } },
                ]}
            />
        );

        expect(within(container.querySelector('[data-licence="lic_1"]')).getByText('Subscription')).toBeInTheDocument();
        expect(within(container.querySelector('[data-licence="lic_1"]')).getByText('Active')).toBeInTheDocument();
        expect(within(container.querySelector('[data-licence="lic_2"]')).getByText('Expired 6 Jan 2026')).toBeInTheDocument();
    });

    it('describes an ended subscription by why it ended', () => {
        const ended = { status: 'canceled', ended_at: '2026-11-30T12:00:00Z' };
        expect(subscriptionNext(ended)).toBe('Ended 30 Nov 2026');
        expect(subscriptionNext({ ...ended, cancel_reason: 'disputed' })).toBe('Ended 30 Nov 2026, payment disputed');
        expect(subscriptionNext({ ...ended, cancel_reason: 'unbillable' })).toBe('Ended 30 Nov 2026, its publisher could not take payments');
    });
});

describe('Subscribe on the website', () => {
    const extension = {
        slug: 'route-optimizer',
        publisher: { id: 'org_pub' },
        price: {
            model: 'subscription',
            amount: 1900,
            interval: 'month',
            currency: 'USD',
            plans: [
                { interval: 'month', amount: 1900 },
                { interval: 'year', amount: 19000 },
            ],
            trial_days: 0,
        },
    };
    const account = { organizations: [{ id: 'org_globex', slug: 'globex', name: 'Globex', role: 'owner', is_personal: false }] };

    it('subscribes on the chosen plan and goes to Stripe', async () => {
        const user = userEvent.setup();
        const assign = vi.fn();
        vi.stubGlobal('location', { ...window.location, assign });
        api.post.mockResolvedValue({ url: 'https://checkout.stripe.com/c/pay/cs_test_2' });
        const { container } = render(<BuyPanel extension={extension} account={account} />);

        expect(screen.getByRole('radio', { name: 'Monthly · $19/mo' })).toBeChecked();
        expect(screen.getByRole('button', { name: 'Subscribe for $19/mo' })).toBeInTheDocument();
        expect(container.querySelector('[data-buy-terms]')).toHaveTextContent('Renews every month until you cancel.');

        await user.click(screen.getByRole('radio', { name: 'Yearly · $190/yr' }));
        expect(container.querySelector('[data-buy-terms]')).toHaveTextContent('Renews every year until you cancel.');
        await user.click(screen.getByRole('button', { name: 'Subscribe for $190/yr' }));

        expect(api.post).toHaveBeenCalledWith('purchases/checkout', { extension: 'route-optimizer', organization: 'globex', interval: 'year' });
        expect(assign).toHaveBeenCalledWith('https://checkout.stripe.com/c/pay/cs_test_2');
        vi.unstubAllGlobals();
    });

    it('offers the free trial, with what is charged after it', async () => {
        const user = userEvent.setup();
        const assign = vi.fn();
        vi.stubGlobal('location', { ...window.location, assign });
        api.post.mockResolvedValue({ url: 'https://checkout.stripe.com/c/pay/cs_test_3' });
        const single = { ...extension, price: { ...extension.price, plans: [{ interval: 'month', amount: 1900 }], trial_days: 14 } };
        const { container } = render(<BuyPanel extension={single} account={account} />);

        expect(screen.queryByRole('radiogroup')).not.toBeInTheDocument();
        expect(container.querySelector('[data-buy-terms]')).toHaveTextContent('Free for 14 days, then $19/mo until you cancel.');
        await user.click(screen.getByRole('button', { name: 'Start 14-day free trial' }));
        expect(api.post).toHaveBeenCalledWith('purchases/checkout', { extension: 'route-optimizer', organization: 'globex', interval: 'month' });
        vi.unstubAllGlobals();
    });

    it('offers Manage instead when the chosen organization already subscribes', async () => {
        const user = userEvent.setup();
        const both = { organizations: [...account.organizations, { id: 'org_initech', slug: 'initech', name: 'Initech', role: 'admin', is_personal: false }] };
        render(<BuyPanel extension={extension} account={both} subscribed={['globex']} />);

        expect(screen.getByText(/Globex subscribes to this extension/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Manage subscription' })).toHaveAttribute('href', '/account/billing/globex');
        expect(screen.queryByRole('button', { name: /Subscribe for/ })).not.toBeInTheDocument();
        expect(screen.queryByRole('radiogroup')).not.toBeInTheDocument();

        await user.selectOptions(screen.getByLabelText('Subscribe for'), 'initech');
        expect(screen.getByRole('button', { name: 'Subscribe for $19/mo' })).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'Manage subscription' })).not.toBeInTheDocument();
    });

    it('asks visitors to sign in to subscribe', () => {
        render(<BuyPanel extension={extension} account={null} />);
        expect(screen.getByRole('link', { name: 'Sign in to subscribe' })).toHaveAttribute('href', '/sign-in');
    });
});

describe('Buy on the website', () => {
    const extension = { slug: 'route-optimizer', publisher: { id: 'org_pub' }, price: { model: 'one_time', amount: 4900, effective_amount: 2900, currency: 'USD', on_sale: true } };

    it('asks visitors to sign in', () => {
        render(<BuyPanel extension={extension} account={null} />);
        expect(screen.getByRole('link', { name: 'Sign in to buy' })).toHaveAttribute('href', '/sign-in');
    });

    it('buys for one of the organizations the account may buy for and goes to Stripe', async () => {
        const user = userEvent.setup();
        const assign = vi.fn();
        vi.stubGlobal('location', { ...window.location, assign });
        api.post.mockResolvedValue({ url: 'https://checkout.stripe.com/c/pay/cs_test_1' });
        const account = {
            organizations: [
                { id: 'org_me', slug: 'me', name: 'Me', role: 'owner', is_personal: true },
                { id: 'org_globex', slug: 'globex', name: 'Globex', role: 'billing', is_personal: false },
                { id: 'org_other', slug: 'other', name: 'Other', role: 'publisher', is_personal: false },
            ],
        };
        render(<BuyPanel extension={extension} account={account} />);

        const select = screen.getByLabelText('Buy for');
        expect(
            within(select)
                .getAllByRole('option')
                .map((option) => option.textContent)
        ).toEqual(['Me', 'Globex']);
        expect(select).toHaveValue('globex');
        await user.click(screen.getByRole('button', { name: 'Buy for $29' }));

        expect(api.post).toHaveBeenCalledWith('purchases/checkout', { extension: 'route-optimizer', organization: 'globex' });
        expect(assign).toHaveBeenCalledWith('https://checkout.stripe.com/c/pay/cs_test_1');
        vi.unstubAllGlobals();
    });

    it('shows why a checkout was refused', async () => {
        const user = userEvent.setup();
        api.post.mockRejectedValue(new ApiError(409, { errors: ['Globex already holds a licence for Route Optimizer. Ask Fleetbase staff for more seats.'] }));
        render(<BuyPanel extension={extension} account={{ organizations: [{ id: 'org_globex', slug: 'globex', name: 'Globex', role: 'admin' }] }} />);

        await user.click(screen.getByRole('button', { name: 'Buy for $29' }));
        expect(screen.getByRole('alert')).toHaveTextContent('Globex already holds a licence');
    });
});
