import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { vi } from 'vitest';
import Instances from '../../pages/Admin/Instances';
import Instance from '../../pages/Admin/Instance';
import { compatAction, isStale, kindLabel, versionsLabel } from './instances';
import { eventLabel, eventSubject } from './events';
import { query } from './Parts';

const { apiGet, get } = vi.hoisted(() => ({ apiGet: vi.fn(), get: vi.fn() }));

vi.mock('../../lib/api', () => ({
    api: { get: apiGet },
    ApiError: class ApiError extends Error {},
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { auth: { account: { id: 'acct_me', is_staff: true } }, flash: null }, url: '/admin/instances' }),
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

const NOW = new Date('2026-12-06T12:00:00Z');
const ACME = { id: 'org_acme', slug: 'acme', name: 'Acme Logistics' };

function instance(overrides = {}) {
    return {
        id: 'inst_prod',
        name: 'Acme production',
        host: 'https://fleet.acme.test',
        kind: 'self_hosted',
        is_platform: false,
        console_version: '0.7.2',
        api_version: '1.6.0',
        status: 'active',
        organization: ACME,
        installs_count: 2,
        seats_count: 1,
        last_seen_at: '2026-12-06T11:00:00Z',
        created_at: '2026-10-01T09:00:00Z',
        ...overrides,
    };
}

const LIST = {
    data: [
        instance(),
        instance({ id: 'inst_quiet', name: 'Acme staging', host: null, installs_count: 0, last_seen_at: '2026-09-01T09:00:00Z' }),
        instance({ id: 'inst_old', name: 'Old box', status: 'revoked', last_seen_at: null }),
        instance({ id: 'inst_cloud', name: 'Fleetbase Cloud', kind: 'cloud', is_platform: true, organization: { id: 'org_fb', slug: 'fleetbase', name: 'Fleetbase' } }),
    ],
    meta: { current_page: 1, last_page: 3, per_page: 25, total: 61, stale_after_days: 30 },
};

function detail(overrides = {}) {
    return instance({
        last_seen_ip: '203.0.113.9',
        registered_by: { id: 'acct_dana', name: 'Dana Owner', username: 'dana' },
        installs: [
            { id: 'i1', extension: { id: 'ext_1', slug: 'route-optimizer', name: 'Route Optimizer' }, release: '1.2.0', status: 'installed', organization: ACME, error: null, installed_at: '2026-11-02T09:00:00Z', created_at: '2026-11-02T08:59:00Z' },
            { id: 'i2', extension: { id: 'ext_2', slug: 'label-printer', name: 'Label Printer' }, release: null, status: 'failed', organization: ACME, error: 'composer require failed', installed_at: null, created_at: '2026-11-03T09:00:00Z' },
        ],
        activations: [
            { id: 'a1', licence: { id: 'lic_1', kind: 'grant', status: 'active', organization: ACME }, extension: { id: 'ext_1', slug: 'route-optimizer', name: 'Route Optimizer' }, release: '1.2.0', activated_at: '2026-11-02T09:00:00Z' },
        ],
        events: [{ id: 'e1', kind: 'instance.registered', actor: { id: 'acct_dana', name: 'Dana Owner', username: 'dana' }, created_at: '2026-10-01T09:00:00Z' }],
        ...overrides,
    });
}

beforeEach(() => {
    apiGet.mockReset();
    get.mockReset();
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(NOW);
});

afterEach(() => {
    vi.useRealTimers();
});

describe('instance helpers', () => {
    it('names the kind, with the cloud platform instance apart', () => {
        expect(kindLabel({ kind: 'self_hosted' })).toBe('Self-hosted');
        expect(kindLabel({ kind: 'cloud' })).toBe('Cloud');
        expect(kindLabel({ kind: 'cloud', is_platform: true })).toBe('Fleetbase Cloud');
    });

    it('calls an active instance stale when it never called or has not for the given days', () => {
        expect(isStale(instance(), 30, NOW)).toBe(false);
        expect(isStale(instance({ last_seen_at: '2026-11-01T00:00:00Z' }), 30, NOW)).toBe(true);
        expect(isStale(instance({ last_seen_at: null }), 30, NOW)).toBe(true);
        expect(isStale(instance({ last_seen_at: null, status: 'revoked' }), 30, NOW)).toBe(false);
        expect(isStale(instance({ last_seen_at: '2026-11-01T00:00:00Z' }), 60, NOW)).toBe(false);
    });

    it('labels versions, events, compatibility actions and builds a query', () => {
        expect(versionsLabel(instance())).toBe('console 0.7.2 · API 1.6.0');
        expect(versionsLabel({ api_version: '1.6.0' })).toBe('API 1.6.0');
        expect(versionsLabel({})).toBe('Not reported');
        expect(eventLabel('instance.registered')).toBe('Registered');
        expect(eventLabel('instance.token_rotated')).toBe('Token rotated');
        expect(eventLabel('release.checks.failed')).toBe('Checks failed');
        expect(eventSubject('instance.registered')).toBe('Instance');
        expect(eventSubject('webhook.received')).toBe('Webhook');
        expect(compatAction('blocked').tone).toBe('fail');
        expect(compatAction('keep').label).toBe('Works as installed');
        expect(compatAction('mystery').label).toBe('mystery');
        expect(query({ q: 'acme', kind: '', status: null, stale: false, page: undefined, organization: 'acme' })).toEqual({ q: 'acme', organization: 'acme' });
    });
});

describe('instances list', () => {
    it('lists each instance with its organization, versions, status and when it was seen', () => {
        render(<Instances instances={LIST} filters={{}} />);

        const row = document.querySelector('[data-instance="inst_prod"]');
        expect(within(row).getByRole('link', { name: /Acme production/ })).toHaveAttribute('href', '/admin/instances/inst_prod');
        expect(within(row).getByText('https://fleet.acme.test')).toBeInTheDocument();
        expect(within(row).getByText('Acme Logistics')).toBeInTheDocument();
        expect(within(row).getByText('Self-hosted')).toBeInTheDocument();
        expect(within(row).getByText('console 0.7.2 · API 1.6.0')).toBeInTheDocument();
        expect(within(row).getByText('Active')).toBeInTheDocument();
        expect(within(row).getByText('1 h ago')).toBeInTheDocument();
        expect(row.querySelector('[data-stale]')).toBeNull();

        const quiet = document.querySelector('[data-instance="inst_quiet"]');
        expect(within(quiet).getByText('No host')).toBeInTheDocument();
        expect(quiet.querySelector('[data-stale]')).not.toBeNull();

        // A revoked instance that never called is not flagged stale.
        const old = document.querySelector('[data-instance="inst_old"]');
        expect(within(old).getByText('Revoked')).toBeInTheDocument();
        expect(within(old).getByText('Never')).toBeInTheDocument();
        expect(old.querySelector('[data-stale]')).toBeNull();

        expect(within(document.querySelector('[data-instance="inst_cloud"]')).getByText('Fleetbase Cloud', { selector: '.tag' })).toBeInTheDocument();
        expect(document.querySelector('[data-total]')).toHaveTextContent('61 instances registered.');
        expect(screen.getByText('Page 1 of 3')).toBeInTheDocument();
    });

    it('sends the search and filters to the server and goes back to the first page', () => {
        render(<Instances instances={{ ...LIST, meta: { ...LIST.meta, current_page: 2 } }} filters={{ kind: 'self_hosted' }} />);

        fireEvent.change(document.querySelector('[data-filter="q"]'), { target: { value: '  acme ' } });
        fireEvent.click(screen.getByRole('button', { name: 'Search' }));
        expect(get).toHaveBeenLastCalledWith('/admin/instances', { kind: 'self_hosted', q: 'acme' }, expect.any(Object));

        fireEvent.change(document.querySelector('[data-filter="status"]'), { target: { value: 'revoked' } });
        expect(get).toHaveBeenLastCalledWith('/admin/instances', { kind: 'self_hosted', q: 'acme', status: 'revoked' }, expect.any(Object));

        fireEvent.change(document.querySelector('[data-filter="kind"]'), { target: { value: '' } });
        expect(get).toHaveBeenLastCalledWith('/admin/instances', { q: 'acme' }, expect.any(Object));

        fireEvent.click(document.querySelector('[data-filter="stale"]'));
        expect(get).toHaveBeenLastCalledWith('/admin/instances', { kind: 'self_hosted', q: 'acme', stale: '1' }, expect.any(Object));

        fireEvent.click(document.querySelector('[data-page="next"]'));
        expect(get).toHaveBeenLastCalledWith('/admin/instances', { kind: 'self_hosted', q: 'acme', page: 3 }, expect.any(Object));
        fireEvent.click(document.querySelector('[data-page="previous"]'));
        expect(get).toHaveBeenLastCalledWith('/admin/instances', { kind: 'self_hosted', q: 'acme', page: 1 }, expect.any(Object));
    });

    it('narrows to one organization from a row and shows that filter', () => {
        const { rerender } = render(<Instances instances={LIST} filters={{}} />);

        fireEvent.click(within(document.querySelector('[data-instance="inst_prod"]')).getByRole('button', { name: 'Acme Logistics' }));
        expect(get).toHaveBeenLastCalledWith('/admin/instances', { organization: 'acme' }, expect.any(Object));

        rerender(<Instances instances={LIST} filters={{ organization: 'acme' }} />);
        expect(document.querySelector('[data-organization-filter]')).toHaveTextContent('acme');
        fireEvent.click(screen.getByRole('button', { name: 'Show every organization' }));
        expect(get).toHaveBeenLastCalledWith('/admin/instances', {}, expect.any(Object));
    });

    it('says when nothing is registered, and when nothing matches', () => {
        const empty = { data: [], meta: { current_page: 1, last_page: 1, per_page: 25, total: 0, stale_after_days: 30 } };
        const { rerender } = render(<Instances instances={empty} filters={{}} />);
        expect(screen.getByText('No instances yet')).toBeInTheDocument();
        expect(document.querySelector('[data-total]')).toBeNull();

        rerender(<Instances instances={empty} filters={{ q: 'nothing' }} />);
        expect(screen.getByText('No instances match')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Clear search and filters' }));
        expect(get).toHaveBeenLastCalledWith('/admin/instances');
    });
});

describe('instance page', () => {
    it('shows the instance, who registered it, its installs, seats and history', () => {
        render(<Instance instance={detail()} />);

        expect(screen.getByRole('heading', { level: 1, name: 'Acme production' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Back to instances' })).toHaveAttribute('href', '/admin/instances');
        expect(within(document.querySelector('[data-fact="organization"]')).getByRole('link', { name: 'Acme Logistics' })).toHaveAttribute('href', '/admin/organizations/acme');
        expect(document.querySelector('[data-fact="registered_by"]')).toHaveTextContent('Dana Owner');
        expect(document.querySelector('[data-fact="last_seen_ip"]')).toHaveTextContent('203.0.113.9');
        expect(document.querySelector('[data-stale]')).toBeNull();

        const installs = document.querySelector('[data-installs]');
        expect(within(installs).getByText('2 extensions installed')).toBeInTheDocument();
        expect(within(installs).getByRole('link', { name: 'Route Optimizer' })).toHaveAttribute('href', '/extensions/route-optimizer');
        expect(within(installs.querySelector('[data-install="label-printer"]')).getByText('Failed')).toBeInTheDocument();
        expect(within(installs).getByText('composer require failed')).toBeInTheDocument();
        // Only the cloud instance installs for other organizations.
        expect(within(installs).queryByRole('columnheader', { name: 'For' })).toBeNull();

        const seats = document.querySelector('[data-seats]');
        expect(within(seats).getByText('1 seat held')).toBeInTheDocument();
        expect(within(seats).getByText('Access grant')).toBeInTheDocument();

        const history = document.querySelector('[data-history]');
        expect(within(history).getByText('Registered')).toBeInTheDocument();
        expect(within(history).getByText('by Dana Owner')).toBeInTheDocument();
    });

    it('flags a revoked, a stale and the cloud instance', () => {
        const { rerender } = render(<Instance instance={detail({ status: 'revoked' })} />);
        expect(screen.getByText(/This instance is revoked/)).toBeInTheDocument();
        expect(document.querySelector('[data-stale]')).toBeNull();

        rerender(<Instance instance={detail({ last_seen_at: null })} />);
        expect(document.querySelector('[data-stale]')).toHaveTextContent('never called the registry');
        expect(document.querySelector('[data-fact="last_seen"]')).toHaveTextContent('Never');

        rerender(<Instance instance={detail({ kind: 'cloud', is_platform: true, installs: [{ ...detail().installs[0], organization: { id: 'org_gx', slug: 'globex', name: 'Globex Freight' } }] })} />);
        const installs = document.querySelector('[data-installs]');
        expect(within(installs).getByRole('columnheader', { name: 'For' })).toBeInTheDocument();
        expect(within(installs).getByText('Globex Freight')).toBeInTheDocument();
    });

    it('says when an instance has no installs, seats or history', () => {
        render(<Instance instance={detail({ installs: [], activations: [], events: [], installs_count: 0, seats_count: 0, registered_by: null })} />);

        expect(screen.getByText('This instance has not reported an install.')).toBeInTheDocument();
        expect(screen.getByText('This instance holds no licence seat.')).toBeInTheDocument();
        expect(screen.getByText('Nothing recorded for this instance.')).toBeInTheDocument();
        expect(document.querySelector('[data-fact="registered_by"]')).toHaveTextContent('—');
    });

    it('checks an upgrade against the registry and lists what each extension needs', async () => {
        apiGet.mockResolvedValue({
            data: [
                { extension: { id: 'ext_1', slug: 'route-optimizer', name: 'Route Optimizer' }, installed: { version: '1.2.0' }, compatible: { version: '1.3.0' }, action: 'update' },
                { extension: { id: 'ext_2', slug: 'label-printer', name: 'Label Printer' }, installed: { version: '0.4.0' }, compatible: null, action: 'blocked' },
            ],
            meta: { compatible: false, blocking: 1, updates_required: 1 },
        });
        render(<Instance instance={detail()} />);
        const section = document.querySelector('[data-upgrade]');

        fireEvent.click(within(section).getByRole('button', { name: 'Check' }));
        expect(within(section).getByRole('alert')).toHaveTextContent('Enter a console version, an API version, or both.');
        expect(apiGet).not.toHaveBeenCalled();

        fireEvent.change(section.querySelector('[data-upgrade-console]'), { target: { value: ' 0.8.1 ' } });
        fireEvent.click(within(section).getByRole('button', { name: 'Check' }));

        await waitFor(() => expect(section.querySelector('[data-upgrade-result="blocked"]')).not.toBeNull());
        expect(apiGet).toHaveBeenCalledWith('admin/instances/inst_prod/compatibility', { console: '0.8.1' });
        expect(section.querySelector('[data-upgrade-result]')).toHaveTextContent('1 extension has no release that works on this version.');
        expect(within(section.querySelector('[data-upgrade-row="route-optimizer"]')).getByText('Needs an update')).toBeInTheDocument();
        expect(within(section.querySelector('[data-upgrade-row="route-optimizer"]')).getByText('1.3.0')).toBeInTheDocument();
        expect(within(section.querySelector('[data-upgrade-row="label-printer"]')).getByText('No release works')).toBeInTheDocument();
    });

    it('shows the registry’s message when the version cannot be read', async () => {
        apiGet.mockRejectedValue(Object.assign(new Error('The given data was invalid.'), { fields: { console: ['The console must be a version such as 0.8.1.'] } }));
        render(<Instance instance={detail()} />);
        const section = document.querySelector('[data-upgrade]');

        fireEvent.change(section.querySelector('[data-upgrade-console]'), { target: { value: 'next' } });
        fireEvent.click(within(section).getByRole('button', { name: 'Check' }));

        await waitFor(() => expect(within(section).getByRole('alert')).toHaveTextContent('The console must be a version such as 0.8.1.'));
        expect(section.querySelector('[data-upgrade-result]')).toBeNull();
    });
});
