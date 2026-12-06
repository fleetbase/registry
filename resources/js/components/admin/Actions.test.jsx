import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { vi } from 'vitest';
import Instance from '../../pages/Admin/Instance';
import Organization from '../../pages/Admin/Organization';
import Account from '../../pages/Admin/Account';

const { apiPost, reload } = vi.hoisted(() => ({ apiPost: vi.fn(), reload: vi.fn() }));

vi.mock('../../lib/api', () => ({
    api: { post: apiPost, get: vi.fn() },
    ApiError: class ApiError extends Error {},
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { auth: { account: { id: 'acct_me', is_staff: true } }, flash: null }, url: '/admin' }),
    Link: ({ href, children, ...rest }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    Head: () => null,
    router: { get: vi.fn(), reload, visit: vi.fn() },
}));

vi.mock('../../layouts/SiteLayout', async () => {
    const { ToastProvider } = await import('../Toasts');
    return { default: ({ children }) => <ToastProvider>{children}</ToastProvider> };
});

const ACME = { id: 'org_acme', slug: 'acme', name: 'Acme Logistics' };

function instance(overrides = {}) {
    return {
        id: 'inst_prod',
        name: 'Acme production',
        host: 'https://fleet.acme.test',
        kind: 'self_hosted',
        is_platform: false,
        status: 'active',
        organization: ACME,
        installs_count: 0,
        seats_count: 1,
        last_seen_at: new Date().toISOString(),
        created_at: '2026-10-01T09:00:00Z',
        removed_at: null,
        installs: [],
        activations: [{ id: 'a1', licence: { id: 'lic_1', kind: 'grant', status: 'active', organization: ACME }, extension: { id: 'ext_1', slug: 'route-optimizer', name: 'Route Optimizer' }, release: '1.2.0', activated_at: '2026-11-02T09:00:00Z' }],
        events: [],
        ...overrides,
    };
}

function organization(overrides = {}) {
    return { id: 'org_acme', slug: 'acme', name: 'Acme Logistics', is_personal: false, is_staff: false, is_verified: false, verified_at: null, has_stripe_account: false, removed_at: null, members: [], instances: [], extensions: [], licences: [], ...overrides };
}

function account(overrides = {}) {
    return {
        id: 'acct_dana',
        name: 'Dana Owner',
        username: 'dana',
        email: 'dana@acme.test',
        email_verified: true,
        status: 'active',
        is_staff: false,
        organizations: [],
        events: [],
        tokens: [
            { id: 'tok_ci', name: 'CI', masked: 'flbp_…a1b2', kind: 'personal', scopes: ['publish'], organization: null, status: 'active' },
            { id: 'tok_web', name: 'Website', masked: 'flbs_…c3d4', kind: 'session', scopes: ['*'], organization: null, status: 'active' },
            { id: 'tok_old', name: 'Old laptop', masked: 'flbp_…ffff', kind: 'personal', scopes: ['read'], organization: null, status: 'revoked' },
        ],
        ...overrides,
    };
}

beforeEach(() => {
    apiPost.mockReset();
    reload.mockReset();
});

describe('revoking an instance', () => {
    it('needs a reason and the instance id typed before it sends', async () => {
        apiPost.mockResolvedValue({ id: 'inst_prod', status: 'revoked', seats_released: 1 });
        render(<Instance instance={instance()} />);

        fireEvent.click(screen.getByRole('button', { name: 'Revoke instance' }));
        const dialog = await screen.findByRole('dialog');
        const submit = dialog.querySelector('[data-confirm-action="revoke-instance"]');
        expect(within(dialog).getByText(/The 1 licence seat it holds is released/)).toBeInTheDocument();

        fireEvent.click(submit);
        expect(within(dialog).getByText('Give a reason: it is recorded with the action.')).toBeInTheDocument();

        fireEvent.change(dialog.querySelector('[data-action-reason]'), { target: { value: 'Token leaked' } });
        fireEvent.change(dialog.querySelector('[data-action-confirm]'), { target: { value: 'inst_other' } });
        fireEvent.click(submit);
        expect(within(dialog).getByText('Type inst_prod to confirm.')).toBeInTheDocument();
        expect(apiPost).not.toHaveBeenCalled();

        fireEvent.change(dialog.querySelector('[data-action-confirm]'), { target: { value: ' inst_prod ' } });
        fireEvent.click(submit);
        await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/admin/instances/inst_prod/revoke', { reason: 'Token leaked', confirm: 'inst_prod' }));
        await waitFor(() => expect(reload).toHaveBeenCalled());
        expect(await screen.findByText('Acme production is revoked. 1 licence seat released.')).toBeInTheDocument();
    });

    it('shows the registry’s refusal and keeps the dialog open', async () => {
        apiPost.mockRejectedValue(Object.assign(new Error('The given data was invalid.'), { field: (name) => (name === 'confirm' ? 'Type the instance id to confirm.' : null) }));
        render(<Instance instance={instance()} />);

        fireEvent.click(screen.getByRole('button', { name: 'Revoke instance' }));
        const dialog = await screen.findByRole('dialog');
        fireEvent.change(dialog.querySelector('[data-action-reason]'), { target: { value: 'Token leaked' } });
        fireEvent.change(dialog.querySelector('[data-action-confirm]'), { target: { value: 'inst_prod' } });
        fireEvent.click(dialog.querySelector('[data-confirm-action="revoke-instance"]'));

        await waitFor(() => expect(within(dialog).getByText('Type the instance id to confirm.')).toBeInTheDocument());
        expect(reload).not.toHaveBeenCalled();
    });

    it('offers reinstate for a revoked instance, and nothing for the cloud instance or a removed one', async () => {
        apiPost.mockResolvedValue({ id: 'inst_prod', status: 'active' });
        const { rerender } = render(<Instance instance={instance({ status: 'revoked' })} />);
        expect(screen.queryByRole('button', { name: 'Revoke instance' })).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'Reinstate' }));
        const dialog = await screen.findByRole('dialog');
        fireEvent.change(dialog.querySelector('[data-action-reason]'), { target: { value: 'Revoked the wrong one' } });
        fireEvent.click(dialog.querySelector('[data-confirm-action="reinstate-instance"]'));
        await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/admin/instances/inst_prod/reinstate', { reason: 'Revoked the wrong one' }));

        rerender(<Instance instance={instance({ kind: 'cloud', is_platform: true })} />);
        expect(document.querySelector('[data-action]')).toBeNull();

        rerender(<Instance instance={instance({ status: 'revoked', removed_at: '2026-11-01T09:00:00Z' })} />);
        expect(document.querySelector('[data-action]')).toBeNull();
        expect(screen.getByText(/This instance was removed/)).toBeInTheDocument();
    });
});

describe('verifying an organization', () => {
    it('verifies without a reason and removes the verification only with one', async () => {
        apiPost.mockResolvedValue({});
        const { rerender } = render(<Organization organization={organization()} />);

        fireEvent.click(screen.getByRole('button', { name: 'Verify' }));
        let dialog = await screen.findByRole('dialog');
        fireEvent.click(dialog.querySelector('[data-confirm-action="verify-organization"]'));
        await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/admin/organizations/org_acme/verify', {}));
        await waitFor(() => expect(reload).toHaveBeenCalledTimes(1));

        rerender(<Organization organization={organization({ is_verified: true, verified_at: '2026-12-06T09:00:00Z' })} />);
        expect(screen.queryByRole('button', { name: 'Verify' })).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Remove verification' }));
        dialog = await screen.findByRole('dialog');
        fireEvent.click(dialog.querySelector('[data-confirm-action="unverify-organization"]'));
        expect(apiPost).toHaveBeenCalledTimes(1);

        fireEvent.change(dialog.querySelector('[data-action-reason]'), { target: { value: 'Sold to another company' } });
        fireEvent.click(dialog.querySelector('[data-confirm-action="unverify-organization"]'));
        await waitFor(() => expect(apiPost).toHaveBeenLastCalledWith('/admin/organizations/org_acme/unverify', { reason: 'Sold to another company' }));

        rerender(<Organization organization={organization({ removed_at: '2026-11-01T09:00:00Z' })} />);
        expect(document.querySelector('[data-action]')).toBeNull();
    });
});

describe('revoking a token', () => {
    it('revokes an active token or session with a reason', async () => {
        apiPost.mockResolvedValue({});
        render(<Account account={account()} />);

        // Only active tokens can be revoked.
        expect(document.querySelector('[data-token="tok_old"] [data-action]')).toBeNull();

        fireEvent.click(document.querySelector('[data-token="tok_ci"] [data-action="revoke-token"]'));
        let dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByText('flbp_…a1b2')).toBeInTheDocument();
        fireEvent.click(dialog.querySelector('[data-confirm-action="revoke-token"]'));
        expect(apiPost).not.toHaveBeenCalled();

        fireEvent.change(dialog.querySelector('[data-action-reason]'), { target: { value: 'Posted in a public issue' } });
        fireEvent.click(dialog.querySelector('[data-confirm-action="revoke-token"]'));
        await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/admin/tokens/tok_ci/revoke', { reason: 'Posted in a public issue' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

        fireEvent.click(document.querySelector('[data-token="tok_web"] [data-action="revoke-token"]'));
        dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByRole('button', { name: 'Revoke session' })).toBeInTheDocument();
    });
});

describe('suspending an account', () => {
    it('needs a reason and the account id typed, and lifts a suspension with a reason', async () => {
        apiPost.mockResolvedValue({});
        const { rerender } = render(<Account account={account()} />);

        fireEvent.click(screen.getByRole('button', { name: 'Suspend account' }));
        let dialog = await screen.findByRole('dialog');
        const submit = dialog.querySelector('[data-confirm-action="suspend-account"]');

        fireEvent.change(dialog.querySelector('[data-action-reason]'), { target: { value: 'Chargeback fraud' } });
        fireEvent.click(submit);
        expect(within(dialog).getByText('Type acct_dana to confirm.')).toBeInTheDocument();
        expect(apiPost).not.toHaveBeenCalled();

        fireEvent.change(dialog.querySelector('[data-action-confirm]'), { target: { value: 'acct_dana' } });
        fireEvent.click(submit);
        await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/admin/accounts/acct_dana/suspend', { reason: 'Chargeback fraud', confirm: 'acct_dana' }));
        await waitFor(() => expect(reload).toHaveBeenCalledTimes(1));

        rerender(<Account account={account({ status: 'suspended', suspension: { reason: 'Chargeback fraud', by: 'acct_me', at: '2026-12-01T09:00:00Z' } })} />);
        expect(screen.queryByRole('button', { name: 'Suspend account' })).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Lift suspension' }));
        dialog = await screen.findByRole('dialog');
        fireEvent.click(dialog.querySelector('[data-confirm-action="unsuspend-account"]'));
        expect(apiPost).toHaveBeenCalledTimes(1);

        fireEvent.change(dialog.querySelector('[data-action-reason]'), { target: { value: 'Bank confirmed the payment' } });
        fireEvent.click(dialog.querySelector('[data-confirm-action="unsuspend-account"]'));
        await waitFor(() => expect(apiPost).toHaveBeenLastCalledWith('/admin/accounts/acct_dana/unsuspend', { reason: 'Bank confirmed the payment' }));
    });

    it('does not offer to suspend a staff account, your own or a removed one', () => {
        const { rerender } = render(<Account account={account({ is_staff: true, tokens: [] })} />);
        expect(document.querySelector('[data-action="suspend"]')).toBeNull();

        rerender(<Account account={account({ id: 'acct_me', tokens: [] })} />);
        expect(document.querySelector('[data-action="suspend"]')).toBeNull();

        rerender(<Account account={account({ status: 'removed', removed_at: '2026-11-01T09:00:00Z', tokens: [] })} />);
        expect(document.querySelector('[data-action="suspend"]')).toBeNull();

        rerender(<Account account={account({ status: 'pending_verification', tokens: [] })} />);
        expect(document.querySelector('[data-action="suspend"]')).not.toBeNull();
    });
});
