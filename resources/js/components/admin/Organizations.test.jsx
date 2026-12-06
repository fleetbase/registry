import { fireEvent, render, screen, within } from '@testing-library/react';
import { vi } from 'vitest';
import Organizations from '../../pages/Admin/Organizations';
import Organization from '../../pages/Admin/Organization';

const { get } = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { auth: { account: { id: 'acct_me', is_staff: true } }, flash: null }, url: '/admin/organizations' }),
    Link: ({ href, children, ...rest }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    Head: () => null,
    router: { get, reload: vi.fn(), visit: vi.fn() },
}));

vi.mock('../../layouts/SiteLayout', async () => {
    const { ToastProvider } = await import('../Toasts');
    return { default: ({ children }) => <ToastProvider>{children}</ToastProvider> };
});

function organization(overrides = {}) {
    return {
        id: 'org_acme',
        slug: 'acme',
        name: 'Acme Logistics',
        is_personal: false,
        is_staff: false,
        is_verified: true,
        verified_at: '2026-10-02T09:00:00Z',
        payout_status: 'enabled',
        has_stripe_account: true,
        members_count: 2,
        instances_count: 1,
        extensions_count: 1,
        licences_count: 1,
        removed_at: null,
        created_at: '2026-10-01T09:00:00Z',
        ...overrides,
    };
}

const LIST = {
    data: [organization(), organization({ id: 'org_dana', slug: 'dana', name: 'Dana', is_personal: true, is_verified: false, members_count: 1 }), organization({ id: 'org_fb', slug: 'fleetbase', name: 'Fleetbase', is_staff: true }), organization({ id: 'org_gone', slug: 'gone', name: 'Gone Freight', is_verified: false, removed_at: '2026-11-01T09:00:00Z' })],
    meta: { current_page: 1, last_page: 2, per_page: 25, total: 30 },
};

function detail(overrides = {}) {
    return organization({
        website: 'https://acme.test',
        members: [
            { id: 'acct_dana', name: 'Dana Owner', username: 'dana', email: 'dana@acme.test', status: 'active', role: 'owner', joined_at: '2026-10-01T09:00:00Z' },
            { id: 'acct_sam', name: null, username: 'sam', email: 'sam@acme.test', status: 'suspended', role: 'billing', joined_at: '2026-10-05T09:00:00Z' },
        ],
        instances: [{ id: 'inst_prod', name: 'Acme production', host: 'https://fleet.acme.test', kind: 'self_hosted', is_platform: false, console_version: '0.7.2', api_version: '1.6.0', status: 'active', installs_count: 2, seats_count: 1, last_seen_at: '2026-12-06T11:00:00Z' }],
        extensions: [
            { id: 'ext_1', slug: 'route-optimizer', name: 'Route Optimizer', status: 'published', visibility: 'public', latest_version: '1.2.0', installs_count: 14 },
            { id: 'ext_2', slug: 'label-printer', name: 'Label Printer', status: 'draft', visibility: 'private', latest_version: null, installs_count: 0 },
        ],
        licences: [{ id: 'lic_1', extension: { id: 'ext_9', slug: 'fleet-insights', name: 'Fleet Insights' }, kind: 'paid', status: 'active', seats_used: 1, max_activations: 3, expires_at: null, created_at: '2026-11-01T09:00:00Z' }],
        ...overrides,
    });
}

beforeEach(() => {
    get.mockReset();
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2026-12-06T12:00:00Z'));
});

afterEach(() => {
    vi.useRealTimers();
});

describe('organizations list', () => {
    it('lists each organization with its type, flags and counts', () => {
        render(<Organizations organizations={LIST} filters={{}} />);

        const acme = document.querySelector('[data-organization="acme"]');
        expect(within(acme).getByRole('link', { name: /Acme Logistics/ })).toHaveAttribute('href', '/admin/organizations/acme');
        expect(within(acme).getByText('Team')).toBeInTheDocument();
        expect(acme.querySelector('[data-flag="verified"]')).not.toBeNull();
        expect(acme.querySelector('[data-flag="staff"]')).toBeNull();
        expect([...acme.querySelectorAll('td.num')].map((cell) => cell.textContent)).toEqual(['2', '1', '1', '1']);

        expect(within(document.querySelector('[data-organization="dana"]')).getByText('Personal')).toBeInTheDocument();
        expect(document.querySelector('[data-organization="fleetbase"] [data-flag="staff"]')).not.toBeNull();
        expect(document.querySelector('[data-organization="gone"] [data-flag="removed"]')).not.toBeNull();
        expect(document.querySelector('[data-total]')).toHaveTextContent('30 organizations.');
        expect(screen.getByRole('link', { name: 'Organizations' })).toHaveAttribute('aria-current', 'page');
    });

    it('sends the search, filters and page to the server', () => {
        render(<Organizations organizations={LIST} filters={{ type: 'team' }} />);

        fireEvent.change(document.querySelector('[data-filter="q"]'), { target: { value: ' acme ' } });
        fireEvent.click(screen.getByRole('button', { name: 'Search' }));
        expect(get).toHaveBeenLastCalledWith('/admin/organizations', { type: 'team', q: 'acme' }, expect.any(Object));

        fireEvent.change(document.querySelector('[data-filter="verified"]'), { target: { value: '0' } });
        expect(get).toHaveBeenLastCalledWith('/admin/organizations', { type: 'team', q: 'acme', verified: '0' }, expect.any(Object));

        fireEvent.click(document.querySelector('[data-filter="publisher"]'));
        expect(get).toHaveBeenLastCalledWith('/admin/organizations', { type: 'team', q: 'acme', publisher: '1' }, expect.any(Object));

        fireEvent.click(document.querySelector('[data-filter="staff"]'));
        expect(get).toHaveBeenLastCalledWith('/admin/organizations', { type: 'team', q: 'acme', staff: '1' }, expect.any(Object));

        fireEvent.click(document.querySelector('[data-page="next"]'));
        expect(get).toHaveBeenLastCalledWith('/admin/organizations', { type: 'team', q: 'acme', page: 2 }, expect.any(Object));
    });

    it('says when nothing matches', () => {
        render(<Organizations organizations={{ data: [], meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 } }} filters={{ q: 'nothing' }} />);

        expect(screen.getByText('No organizations match')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Clear search and filters' }));
        expect(get).toHaveBeenLastCalledWith('/admin/organizations');
    });
});

describe('organization page', () => {
    it('shows the organization with its members, instances, extensions and licences', () => {
        render(<Organization organization={detail()} />);

        expect(screen.getByRole('heading', { level: 1, name: 'Acme Logistics' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Back to organizations' })).toHaveAttribute('href', '/admin/organizations');
        expect(document.querySelector('[data-fact="payouts"]')).toHaveTextContent('Payouts on');
        expect(document.querySelector('[data-fact="verified"]')).not.toHaveTextContent('No');

        const members = document.querySelector('[data-section="members"]');
        expect(within(members).getByText('2 members')).toBeInTheDocument();
        expect(within(members).getByRole('link', { name: 'dana@acme.test' })).toHaveAttribute('href', 'mailto:dana@acme.test');
        expect(within(members.querySelector('[data-member="acct_dana"]')).getByText('Owner')).toBeInTheDocument();
        expect(within(members.querySelector('[data-member="acct_sam"]')).getByText('Suspended')).toBeInTheDocument();

        const instances = document.querySelector('[data-section="instances"]');
        expect(within(instances).getByRole('link', { name: /Acme production/ })).toHaveAttribute('href', '/admin/instances/inst_prod');
        expect(within(instances).getByText('console 0.7.2 · API 1.6.0')).toBeInTheDocument();

        const extensions = document.querySelector('[data-section="extensions"]');
        expect(within(extensions).getByRole('link', { name: 'Route Optimizer' })).toHaveAttribute('href', '/extensions/route-optimizer');
        // A draft has no public page to link to.
        expect(within(extensions).queryByRole('link', { name: 'Label Printer' })).toBeNull();
        expect(extensions.querySelector('[data-extension="label-printer"] [data-visibility="private"]')).not.toBeNull();

        const licences = document.querySelector('[data-section="licences"]');
        expect(within(licences).getByText('Fleet Insights')).toBeInTheDocument();
        expect(within(licences).getByText('Paid')).toBeInTheDocument();
        expect(within(licences).getByText('1 of 3')).toBeInTheDocument();
    });

    it('says what an organization does not have', () => {
        render(<Organization organization={detail({ members: [], instances: [], extensions: [], licences: [], members_count: 0, instances_count: 0, extensions_count: 0, licences_count: 0, has_stripe_account: false, is_verified: false, verified_at: null, removed_at: '2026-11-01T09:00:00Z', website: null })} />);

        expect(document.querySelector('[data-fact="payouts"]')).toHaveTextContent('No Stripe account');
        expect(document.querySelector('[data-fact="verified"]')).toHaveTextContent('No');
        expect(screen.getByText(/This organization was removed/)).toBeInTheDocument();
        expect(screen.getByText('This organization has no members.')).toBeInTheDocument();
        expect(screen.getByText('This organization has not connected an instance.')).toBeInTheDocument();
        expect(screen.getByText('This organization has no listings.')).toBeInTheDocument();
        expect(screen.getByText('This organization holds no licences.')).toBeInTheDocument();
    });
});
