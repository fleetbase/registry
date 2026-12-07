import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { vi } from 'vitest';
import Accounts from '../../pages/Admin/Accounts';
import Account from '../../pages/Admin/Account';

const { apiPost, get, visit } = vi.hoisted(() => ({ apiPost: vi.fn(), get: vi.fn(), visit: vi.fn() }));

vi.mock('../../lib/api', () => ({
    api: { post: apiPost },
    ApiError: class ApiError extends Error {},
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { auth: { account: { id: 'acct_me', is_staff: true } }, flash: null }, url: '/admin/accounts' }),
    Link: ({ href, children, ...rest }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    Head: () => null,
    router: { get, visit, reload: vi.fn() },
}));

vi.mock('../../layouts/SiteLayout', async () => {
    const { ToastProvider } = await import('../Toasts');
    return { default: ({ children }) => <ToastProvider>{children}</ToastProvider> };
});

function account(overrides = {}) {
    return {
        id: 'acct_dana',
        name: 'Dana Owner',
        username: 'dana',
        email: 'd•••@a•••.test',
        email_verified: true,
        status: 'active',
        is_staff: false,
        organizations_count: 2,
        last_login_at: '2026-12-06T11:00:00Z',
        created_at: '2026-10-01T09:00:00Z',
        ...overrides,
    };
}

const LIST = {
    data: [account(), account({ id: 'acct_sam', name: null, username: 'sam', status: 'pending_verification', email_verified: false, last_login_at: null }), account({ id: 'acct_rae', name: 'Rae Blocked', username: null, status: 'suspended' }), account({ id: 'acct_staff', name: 'Staff Reviewer', is_staff: true })],
    meta: { current_page: 1, last_page: 2, per_page: 25, total: 40 },
};

function detail(overrides = {}) {
    return account({
        email: 'dana@acme.test',
        email_verified_at: '2026-10-01T09:05:00Z',
        github_login: 'dana-gh',
        timezone: 'Europe/London',
        last_login_ip: '203.0.113.9',
        removed_at: null,
        suspension: null,
        organizations: [
            { id: 'org_acme', slug: 'acme', name: 'Acme Logistics', is_personal: false, is_staff: false, role: 'owner', joined_at: '2026-10-01T09:00:00Z' },
            { id: 'org_dana', slug: 'dana', name: 'Dana', is_personal: true, is_staff: false, role: 'owner', joined_at: '2026-10-01T09:00:00Z' },
        ],
        tokens: [
            { id: 'tok_ci', name: 'CI', masked: 'flbp_…a1b2', kind: 'personal', scopes: ['publish'], organization: { id: 'org_acme', slug: 'acme', name: 'Acme Logistics' }, status: 'active', expires_at: '2027-01-05T09:00:00Z', last_used_at: '2026-12-05T09:00:00Z', last_used_ip: '198.51.100.7', revoked_at: null, created_at: '2026-11-01T09:00:00Z' },
            { id: 'tok_old', name: 'Old laptop', masked: 'flbp_…ffff', kind: 'personal', scopes: ['read'], organization: null, status: 'revoked', expires_at: null, last_used_at: null, last_used_ip: null, revoked_at: '2026-11-02T09:00:00Z', created_at: '2026-10-02T09:00:00Z' },
        ],
        events: [
            { id: 'e1', kind: 'admin.account_viewed', actor: { id: 'acct_me', name: 'Staff Reviewer', username: 'staff' }, created_at: '2026-12-06T11:59:00Z' },
            { id: 'e2', kind: 'account.login', actor: { id: 'acct_dana', name: 'Dana Owner', username: 'dana' }, created_at: '2026-12-06T11:00:00Z' },
        ],
        ...overrides,
    });
}

beforeEach(() => {
    apiPost.mockReset();
    get.mockReset();
    visit.mockReset();
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2026-12-06T12:00:00Z'));
});

afterEach(() => {
    vi.useRealTimers();
});

describe('accounts list', () => {
    it('lists each account with a masked email address, its status and when it signed in', () => {
        render(<Accounts accounts={LIST} filters={{}} />);

        const dana = document.querySelector('[data-account="acct_dana"]');
        expect(within(dana).getByRole('link', { name: /Dana Owner/ })).toHaveAttribute('href', '/admin/accounts/acct_dana');
        expect(within(dana).getByText('d•••@a•••.test')).toBeInTheDocument();
        expect(within(dana).getByText('Active')).toBeInTheDocument();
        expect(within(dana).getByText('1 h ago')).toBeInTheDocument();
        expect(dana.querySelector('[data-flag="staff"]')).toBeNull();

        const sam = document.querySelector('[data-account="acct_sam"]');
        expect(within(sam).getByRole('link', { name: /sam/ })).toBeInTheDocument();
        expect(within(sam).getByText('Email not verified')).toBeInTheDocument();
        expect(within(sam).getByText('Never')).toBeInTheDocument();

        expect(within(document.querySelector('[data-account="acct_rae"]')).getByText('Suspended')).toBeInTheDocument();
        expect(document.querySelector('[data-account="acct_staff"] [data-flag="staff"]')).not.toBeNull();
        expect(document.querySelector('[data-total]')).toHaveTextContent('40 accounts.');
    });

    it('sends a name search and the filters to the server', () => {
        render(<Accounts accounts={LIST} filters={{}} />);

        fireEvent.change(document.querySelector('[data-filter="q"]'), { target: { value: ' dana ' } });
        fireEvent.click(screen.getByRole('button', { name: 'Search' }));
        expect(get).toHaveBeenLastCalledWith('/admin/accounts', { q: 'dana' }, expect.any(Object));
        expect(apiPost).not.toHaveBeenCalled();

        fireEvent.change(document.querySelector('[data-filter="status"]'), { target: { value: 'suspended' } });
        expect(get).toHaveBeenLastCalledWith('/admin/accounts', { q: 'dana', status: 'suspended' }, expect.any(Object));

        fireEvent.click(document.querySelector('[data-filter="staff"]'));
        expect(get).toHaveBeenLastCalledWith('/admin/accounts', { q: 'dana', staff: '1' }, expect.any(Object));

        fireEvent.click(document.querySelector('[data-page="next"]'));
        expect(get).toHaveBeenLastCalledWith('/admin/accounts', { q: 'dana', page: 2 }, expect.any(Object));
    });

    it('opens the account behind a full email address without putting the address in a URL', async () => {
        apiPost.mockResolvedValue({ id: 'acct_dana' });
        render(<Accounts accounts={LIST} filters={{}} />);

        fireEvent.change(document.querySelector('[data-filter="q"]'), { target: { value: ' dana@acme.test ' } });
        fireEvent.click(screen.getByRole('button', { name: 'Search' }));

        await waitFor(() => expect(visit).toHaveBeenCalledWith('/admin/accounts/acct_dana'));
        expect(apiPost).toHaveBeenCalledWith('admin/accounts/lookup', { email: 'dana@acme.test' });
        expect(get).not.toHaveBeenCalled();
    });

    it('says when no account has the email address', async () => {
        apiPost.mockRejectedValue(new Error('No account has this email address.'));
        render(<Accounts accounts={LIST} filters={{}} />);

        fireEvent.change(document.querySelector('[data-filter="q"]'), { target: { value: 'nobody@acme.test' } });
        fireEvent.click(screen.getByRole('button', { name: 'Search' }));

        await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('No account has this email address.'));
        expect(visit).not.toHaveBeenCalled();
    });

    it('says when nothing matches', () => {
        render(<Accounts accounts={{ data: [], meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 } }} filters={{ q: 'nothing' }} />);

        expect(screen.getByText('No accounts match')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Clear search and filters' }));
        expect(get).toHaveBeenLastCalledWith('/admin/accounts');
    });
});

describe('account page', () => {
    it('shows the account, its organizations, its tokens and its history', () => {
        render(<Account account={detail()} />);

        expect(screen.getByRole('heading', { level: 1, name: 'Dana Owner' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Back to accounts' })).toHaveAttribute('href', '/admin/accounts');
        expect(within(document.querySelector('[data-fact="email"]')).getByRole('link', { name: 'dana@acme.test' })).toHaveAttribute('href', 'mailto:dana@acme.test');
        expect(document.querySelector('[data-fact="last_login_ip"]')).toHaveTextContent('203.0.113.9');
        expect(document.querySelector('[data-suspension]')).toBeNull();

        const organizations = document.querySelector('[data-section="organizations"]');
        expect(within(organizations).getByRole('link', { name: 'Acme Logistics' })).toHaveAttribute('href', '/admin/organizations/acme');
        expect(within(organizations.querySelector('[data-organization="dana"]')).getByText('Personal')).toBeInTheDocument();

        const tokens = document.querySelector('[data-section="tokens"]');
        const ci = tokens.querySelector('[data-token="tok_ci"]');
        expect(within(ci).getByText('flbp_…a1b2')).toBeInTheDocument();
        expect(within(ci).getByText('Personal token')).toBeInTheDocument();
        expect(within(ci).getByText('for Acme Logistics')).toBeInTheDocument();
        expect(within(ci).getByText('publish')).toBeInTheDocument();
        expect(within(ci).getByText('Active')).toBeInTheDocument();
        expect(within(ci).getByText('198.51.100.7')).toBeInTheDocument();
        expect(within(tokens.querySelector('[data-token="tok_old"]')).getByText('Revoked')).toBeInTheDocument();

        const history = document.querySelector('[data-history]');
        expect(within(history).getByText('Opened by staff')).toBeInTheDocument();
        expect(within(history).getByText('by Staff Reviewer')).toBeInTheDocument();
        expect(within(history).getByText('Signed in')).toBeInTheDocument();
    });

    it('says why an account is suspended, and what an account does not have', () => {
        const { rerender } = render(<Account account={detail({ status: 'suspended', suspension: { reason: 'Chargeback fraud', by: 'acct_me', at: '2026-12-01T09:00:00Z' } })} />);
        expect(document.querySelector('[data-suspension]')).toHaveTextContent('Reason: Chargeback fraud');

        rerender(<Account account={detail({ organizations: [], tokens: [], events: [], organizations_count: 0, email_verified: false, last_login_at: null, last_login_ip: null, github_login: null })} />);
        expect(screen.getByText('This account belongs to no organization.')).toBeInTheDocument();
        expect(screen.getByText('This account has no tokens or sessions.')).toBeInTheDocument();
        expect(screen.getByText('Nothing recorded for this account.')).toBeInTheDocument();
        expect(document.querySelector('[data-fact="email_verified"]')).toHaveTextContent('No');
        expect(document.querySelector('[data-fact="last_login"]')).toHaveTextContent('Never');
    });
});
