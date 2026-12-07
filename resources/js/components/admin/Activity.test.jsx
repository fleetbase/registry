import { fireEvent, render, screen, within } from '@testing-library/react';
import { vi } from 'vitest';
import Activity, { detailText, subjectHref } from '../../pages/Admin/Activity';

const { get } = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { auth: { account: { id: 'acct_me', is_staff: true } }, flash: null }, url: '/admin/activity' }),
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

const DANA = { id: 'acct_dana', name: 'Dana Owner', username: 'dana' };

const LOG = {
    data: [
        { id: 'e1', kind: 'extension.suspended', actor: { id: 'acct_me', name: 'Staff Reviewer', username: 'staff' }, created_at: '2026-12-06T11:00:00Z', subject: { type: 'ext', id: 'ext_route', label: 'Route Optimizer', slug: 'route-optimizer' }, detail: { reason: 'Ships a miner' } },
        { id: 'e2', kind: 'account.login', actor: DANA, created_at: '2026-12-06T10:00:00Z', subject: { type: 'acct', id: 'acct_dana', label: 'Dana Owner', slug: null }, detail: { via: 'password' } },
        { id: 'e3', kind: 'organization.updated', actor: DANA, created_at: '2026-12-05T10:00:00Z', subject: { type: 'org', id: 'org_acme', label: 'Acme Logistics', slug: 'acme' }, detail: { fields: ['name', 'website'] } },
        { id: 'e4', kind: 'licence.revoked', actor: null, created_at: '2026-12-04T10:00:00Z', subject: { type: 'lic', id: 'lic_1', label: null, slug: null }, detail: {} },
        { id: 'e5', kind: 'webhook.received', actor: null, created_at: '2026-12-03T10:00:00Z', subject: null, detail: {} },
    ],
    meta: { current_page: 1, last_page: 4, per_page: 50, total: 180 },
};

beforeEach(() => {
    get.mockReset();
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2026-12-06T12:00:00Z'));
});

afterEach(() => {
    vi.useRealTimers();
});

describe('activity helpers', () => {
    it('links a subject to its admin page when there is one', () => {
        expect(subjectHref({ type: 'acct', id: 'acct_1' })).toBe('/admin/accounts/acct_1');
        expect(subjectHref({ type: 'org', id: 'org_1', slug: 'acme' })).toBe('/admin/organizations/acme');
        expect(subjectHref({ type: 'inst', id: 'inst_1' })).toBe('/admin/instances/inst_1');
        expect(subjectHref({ type: 'ext', id: 'ext_1' })).toBe('/admin/extensions?q=ext_1');
        expect(subjectHref({ type: 'lic', id: 'lic_1' })).toBeNull();
        expect(subjectHref(null)).toBeNull();
    });

    it('reads the shown details as text', () => {
        expect(detailText({ reason: 'Ships a miner', fields: ['name', 'website'] })).toBe('reason: Ships a miner · fields: name, website');
        expect(detailText({})).toBe('');
        expect(detailText()).toBe('');
    });
});

describe('activity page', () => {
    it('lists what happened, to what, by whom and with which details', () => {
        render(<Activity events={LOG} filters={{}} />);

        const suspended = document.querySelector('[data-event="extension.suspended"]');
        expect(within(suspended).getByText('Suspended')).toBeInTheDocument();
        expect(within(suspended).getByText('Extension')).toBeInTheDocument();
        expect(within(suspended).getByRole('link', { name: 'Route Optimizer' })).toHaveAttribute('href', '/admin/extensions?q=ext_route');
        expect(within(suspended).getByRole('link', { name: 'Staff Reviewer' })).toHaveAttribute('href', '/admin/accounts/acct_me');
        expect(within(suspended).getByText('reason: Ships a miner')).toBeInTheDocument();

        const login = document.querySelector('[data-event="account.login"]');
        expect(within(login).getByText('Signed in')).toBeInTheDocument();
        expect(within(login).getAllByRole('link', { name: 'Dana Owner' })[0]).toHaveAttribute('href', '/admin/accounts/acct_dana');

        expect(within(document.querySelector('[data-event="organization.updated"]')).getByText('fields: name, website')).toBeInTheDocument();

        // A subject with no page is named by its id and not linked; no subject and no actor read as dashes.
        const licence = document.querySelector('[data-event="licence.revoked"]');
        expect(within(licence).getByText('lic_1')).toBeInTheDocument();
        expect(within(licence).queryByRole('link')).toBeNull();
        expect(document.querySelector('[data-event="webhook.received"]').querySelector('[data-only-subject]')).toBeNull();

        expect(document.querySelector('[data-total]')).toHaveTextContent('180 events.');
        expect(screen.getByText('Page 1 of 4')).toBeInTheDocument();
    });

    it('sends the filters to the server', () => {
        render(<Activity events={LOG} filters={{ kind: 'account' }} />);

        fireEvent.change(document.querySelector('[data-filter="subject"]'), { target: { value: ' acct_dana ' } });
        fireEvent.change(document.querySelector('[data-filter="actor"]'), { target: { value: 'acct_me' } });
        fireEvent.change(document.querySelector('[data-filter="from"]'), { target: { value: '2026-12-01' } });
        fireEvent.click(screen.getByRole('button', { name: 'Filter' }));
        expect(get).toHaveBeenLastCalledWith('/admin/activity', { kind: 'account', subject: 'acct_dana', actor: 'acct_me', from: '2026-12-01' }, expect.any(Object));

        fireEvent.change(document.querySelector('[data-filter="kind"]'), { target: { value: '' } });
        expect(get).toHaveBeenLastCalledWith('/admin/activity', { subject: 'acct_dana', actor: 'acct_me', from: '2026-12-01' }, expect.any(Object));

        fireEvent.click(document.querySelector('[data-page="next"]'));
        expect(get).toHaveBeenLastCalledWith('/admin/activity', { kind: 'account', subject: 'acct_dana', actor: 'acct_me', from: '2026-12-01', page: 2 }, expect.any(Object));
    });

    it('narrows to one kind or one subject from a row', () => {
        const { rerender } = render(<Activity events={LOG} filters={{}} />);

        fireEvent.click(within(document.querySelector('[data-event="account.login"]')).getByRole('button', { name: 'account.login' }));
        expect(get).toHaveBeenLastCalledWith('/admin/activity', { kind: 'account.login' }, expect.any(Object));

        fireEvent.click(document.querySelector('[data-event="organization.updated"] [data-only-subject]'));
        expect(get).toHaveBeenLastCalledWith('/admin/activity', { subject: 'org_acme' }, expect.any(Object));
        expect(document.querySelector('[data-filter="subject"]')).toHaveValue('org_acme');

        // A whole kind is shown as a chip that can be dropped.
        rerender(<Activity events={LOG} filters={{ kind: 'account.login' }} />);
        expect(document.querySelector('[data-kind-filter]')).toHaveTextContent('account.login');
        fireEvent.click(screen.getByRole('button', { name: 'Show every kind' }));
        expect(get).toHaveBeenLastCalledWith('/admin/activity', { subject: 'org_acme' }, expect.any(Object));
    });

    it('says when nothing is recorded, and when nothing matches', () => {
        const empty = { data: [], meta: { current_page: 1, last_page: 1, per_page: 50, total: 0 } };
        const { rerender } = render(<Activity events={empty} filters={{}} />);
        expect(screen.getByText('Nothing recorded yet')).toBeInTheDocument();

        rerender(<Activity events={empty} filters={{ kind: 'token' }} />);
        expect(screen.getByText('Nothing matches')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Clear filters' }));
        expect(get).toHaveBeenLastCalledWith('/admin/activity');
    });
});
