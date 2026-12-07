import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { vi } from 'vitest';
import Extensions from '../../pages/Admin/Extensions';
import Licences from '../../pages/Admin/Licences';

const { apiPost, apiPut, get, reload } = vi.hoisted(() => ({ apiPost: vi.fn(), apiPut: vi.fn(), get: vi.fn(), reload: vi.fn() }));

vi.mock('../../lib/api', () => ({
    api: { post: apiPost, put: apiPut },
    ApiError: class ApiError extends Error {},
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { auth: { account: { id: 'acct_me', is_staff: true } }, flash: null }, url: '/admin/extensions' }),
    Link: ({ href, children, ...rest }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    Head: () => null,
    router: { get, reload, visit: vi.fn() },
}));

vi.mock('../../layouts/SiteLayout', async () => {
    const { ToastProvider } = await import('../Toasts');
    return { default: ({ children }) => <ToastProvider>{children}</ToastProvider> };
});

const ACME = { id: 'org_acme', slug: 'acme', name: 'Acme Logistics' };

function extension(overrides = {}) {
    return {
        id: 'ext_route',
        slug: 'route-optimizer',
        name: 'Route Optimizer',
        status: 'published',
        visibility: 'public',
        is_featured: false,
        is_paid: true,
        organization: ACME,
        latest_version: '1.2.0',
        installs_count: 14,
        licences_count: 3,
        suspension_reason: null,
        published_at: '2026-10-02T09:00:00Z',
        removed_at: null,
        created_at: '2026-10-01T09:00:00Z',
        ...overrides,
    };
}

const LIST = {
    data: [
        extension(),
        extension({ id: 'ext_label', slug: 'label-printer', name: 'Label Printer', status: 'draft', visibility: 'private', latest_version: null, installs_count: 0, licences_count: 0 }),
        extension({ id: 'ext_bad', slug: 'bad-idea', name: 'Bad Idea', status: 'suspended', suspension_reason: 'Ships a miner' }),
        extension({ id: 'ext_star', slug: 'fleet-insights', name: 'Fleet Insights', is_featured: true }),
    ],
    meta: { current_page: 1, last_page: 2, per_page: 25, total: 30 },
};

function licence(overrides = {}) {
    return {
        id: 'lic_1',
        extension: { id: 'ext_route', slug: 'route-optimizer', name: 'Route Optimizer' },
        organization: ACME,
        purchase: null,
        kind: 'paid',
        status: 'active',
        max_activations: 3,
        seats_used: 1,
        expires_at: null,
        created_at: '2026-11-01T09:00:00Z',
        ...overrides,
    };
}

const LICENCES = {
    data: [licence(), licence({ id: 'lic_2', kind: 'grant', max_activations: null, seats_used: 0 }), licence({ id: 'lic_3', status: 'revoked', revoked_reason: 'disputed' })],
    meta: { current_page: 1, last_page: 1, per_page: 25, total: 3 },
};

beforeEach(() => {
    [apiPost, apiPut, get, reload].forEach((mock) => mock.mockReset());
});

describe('extensions list', () => {
    it('lists every listing with its publisher, status and numbers', () => {
        render(<Extensions extensions={LIST} filters={{}} />);

        const route = document.querySelector('[data-extension="route-optimizer"]');
        expect(within(route).getByRole('link', { name: 'Route Optimizer' })).toHaveAttribute('href', '/extensions/route-optimizer');
        expect(within(route).getByRole('link', { name: 'Acme Logistics' })).toHaveAttribute('href', '/admin/organizations/acme');
        expect(within(route).getByText('Published')).toBeInTheDocument();
        expect(within(route).getByText('1.2.0')).toBeInTheDocument();
        expect(within(route).getByRole('link', { name: '3' })).toHaveAttribute('href', '/admin/licences?extension=route-optimizer');

        // A draft has no public page; a private listing says so.
        const draft = document.querySelector('[data-extension="label-printer"]');
        expect(within(draft).queryByRole('link', { name: 'Label Printer' })).toBeNull();
        expect(draft.querySelector('[data-visibility="private"]')).not.toBeNull();
        expect(draft.querySelector('[data-action="feature"]')).toBeNull();

        const bad = document.querySelector('[data-extension="bad-idea"]');
        expect(within(bad).getByText('Ships a miner')).toBeInTheDocument();
        expect(bad.querySelector('[data-action="lift"]')).not.toBeNull();
        expect(bad.querySelector('[data-action="suspend"]')).toBeNull();

        expect(document.querySelector('[data-extension="fleet-insights"] [data-flag="featured"]')).not.toBeNull();
        expect(document.querySelector('[data-total]')).toHaveTextContent('30 listings.');
    });

    it('sends the search and filters to the server', () => {
        render(<Extensions extensions={LIST} filters={{ organization: 'acme' }} />);

        fireEvent.change(document.querySelector('[data-filter="q"]'), { target: { value: 'route' } });
        fireEvent.click(screen.getByRole('button', { name: 'Search' }));
        expect(get).toHaveBeenLastCalledWith('/admin/extensions', { organization: 'acme', q: 'route' }, expect.any(Object));

        fireEvent.change(document.querySelector('[data-filter="status"]'), { target: { value: 'suspended' } });
        expect(get).toHaveBeenLastCalledWith('/admin/extensions', { organization: 'acme', q: 'route', status: 'suspended' }, expect.any(Object));

        fireEvent.change(document.querySelector('[data-filter="visibility"]'), { target: { value: 'private' } });
        expect(get).toHaveBeenLastCalledWith('/admin/extensions', { organization: 'acme', q: 'route', visibility: 'private' }, expect.any(Object));

        fireEvent.click(document.querySelector('[data-filter="featured"]'));
        expect(get).toHaveBeenLastCalledWith('/admin/extensions', { organization: 'acme', q: 'route', featured: '1' }, expect.any(Object));

        expect(document.querySelector('[data-organization-filter]')).toHaveTextContent('acme');
        fireEvent.click(screen.getByRole('button', { name: 'Show every publisher' }));
        expect(get).toHaveBeenLastCalledWith('/admin/extensions', { q: 'route' }, expect.any(Object));
    });

    it('features a published listing and stops featuring one', async () => {
        apiPut.mockResolvedValue({});
        render(<Extensions extensions={LIST} filters={{}} />);

        fireEvent.click(within(document.querySelector('[data-extension="route-optimizer"]')).getByRole('button', { name: 'Feature' }));
        await waitFor(() => expect(reload).toHaveBeenCalledTimes(1));
        expect(apiPut).toHaveBeenLastCalledWith('/admin/extensions/route-optimizer/featured', { featured: true });

        fireEvent.click(within(document.querySelector('[data-extension="fleet-insights"]')).getByRole('button', { name: 'Stop featuring' }));
        await waitFor(() => expect(reload).toHaveBeenCalledTimes(2));
        expect(apiPut).toHaveBeenLastCalledWith('/admin/extensions/fleet-insights/featured', { featured: false });
    });

    it('suspends a listing with a reason and lifts a suspension', async () => {
        apiPost.mockResolvedValue({});
        render(<Extensions extensions={LIST} filters={{}} />);

        fireEvent.click(within(document.querySelector('[data-extension="route-optimizer"]')).getByRole('button', { name: 'Suspend' }));
        const dialog = await screen.findByRole('dialog');
        fireEvent.click(dialog.querySelector('[data-confirm-suspend]'));
        expect(apiPost).not.toHaveBeenCalled();

        fireEvent.change(within(dialog).getByRole('textbox'), { target: { value: 'Ships a miner' } });
        fireEvent.click(dialog.querySelector('[data-confirm-suspend]'));
        await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/admin/extensions/route-optimizer/suspend', { reason: 'Ships a miner' }));
        await waitFor(() => expect(reload).toHaveBeenCalled());

        fireEvent.click(within(document.querySelector('[data-extension="bad-idea"]')).getByRole('button', { name: 'Lift suspension' }));
        const lift = await screen.findByRole('dialog');
        fireEvent.click(lift.querySelector('[data-confirm-lift]'));
        await waitFor(() => expect(apiPost).toHaveBeenLastCalledWith('/admin/extensions/bad-idea/unsuspend', {}));
    });
});

describe('licences list', () => {
    it('lists each licence with who holds it, its kind, status and seats', () => {
        render(<Licences licences={LICENCES} filters={{}} />);

        const paid = document.querySelector('[data-licence="lic_1"]');
        expect(within(paid).getByRole('link', { name: 'Acme Logistics' })).toHaveAttribute('href', '/admin/organizations/acme');
        expect(within(paid).getByText('Paid')).toBeInTheDocument();
        expect(within(paid).getByText('1 of 3')).toBeInTheDocument();
        expect(paid.querySelector('[data-action="revoke"]')).not.toBeNull();

        expect(within(document.querySelector('[data-licence="lic_2"]')).getByText('Access grant')).toBeInTheDocument();

        const revoked = document.querySelector('[data-licence="lic_3"]');
        expect(within(revoked).getByText('Payment disputed')).toBeInTheDocument();
        expect(revoked.querySelector('[data-action="reinstate"]')).not.toBeNull();
        expect(document.querySelector('[data-total]')).toHaveTextContent('3 licences.');
    });

    it('filters by kind, status and the extension of a row, and drops a filter', () => {
        render(<Licences licences={LICENCES} filters={{ organization: 'acme' }} />);

        fireEvent.change(document.querySelector('[data-filter="kind"]'), { target: { value: 'grant' } });
        expect(get).toHaveBeenLastCalledWith('/admin/licences', { organization: 'acme', kind: 'grant' }, expect.any(Object));

        fireEvent.change(document.querySelector('[data-filter="status"]'), { target: { value: 'revoked' } });
        expect(get).toHaveBeenLastCalledWith('/admin/licences', { organization: 'acme', status: 'revoked' }, expect.any(Object));

        fireEvent.click(within(document.querySelector('[data-licence="lic_1"]')).getByRole('button', { name: 'Route Optimizer' }));
        expect(get).toHaveBeenLastCalledWith('/admin/licences', { organization: 'acme', extension: 'route-optimizer' }, expect.any(Object));

        expect(document.querySelector('[data-chip="organization"]')).toHaveTextContent('acme');
        fireEvent.click(screen.getByRole('button', { name: 'Show every organization' }));
        expect(get).toHaveBeenLastCalledWith('/admin/licences', {}, expect.any(Object));
    });

    it('revokes a licence only with a reason, and reinstates one', async () => {
        apiPost.mockResolvedValue({});
        render(<Licences licences={LICENCES} filters={{}} />);

        fireEvent.click(document.querySelector('[data-licence="lic_1"] [data-action="revoke"]'));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByText(/Acme Logistics’s licence for Route Optimizer/)).toBeInTheDocument();

        fireEvent.click(dialog.querySelector('[data-confirm-action="revoke-licence"]'));
        expect(apiPost).not.toHaveBeenCalled();
        expect(within(dialog).getByText('Give a reason: it is recorded with the action.')).toBeInTheDocument();

        fireEvent.change(dialog.querySelector('[data-action-reason]'), { target: { value: ' Chargeback abuse ' } });
        fireEvent.click(dialog.querySelector('[data-confirm-action="revoke-licence"]'));
        await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/admin/licences/lic_1/revoke', { reason: 'Chargeback abuse' }));
        await waitFor(() => expect(reload).toHaveBeenCalled());

        fireEvent.click(document.querySelector('[data-licence="lic_3"] [data-action="reinstate"]'));
        const reinstate = await screen.findByRole('dialog');
        fireEvent.click(reinstate.querySelector('[data-confirm-action="reinstate-licence"]'));
        await waitFor(() => expect(apiPost).toHaveBeenLastCalledWith('/admin/licences/lic_3/reinstate', {}));
    });

    it('shows the registry’s message when an action is refused', async () => {
        apiPost.mockRejectedValue(new Error('This licence is already revoked.'));
        render(<Licences licences={LICENCES} filters={{}} />);

        fireEvent.click(document.querySelector('[data-licence="lic_1"] [data-action="revoke"]'));
        const dialog = await screen.findByRole('dialog');
        fireEvent.change(dialog.querySelector('[data-action-reason]'), { target: { value: 'Chargeback abuse' } });
        fireEvent.click(dialog.querySelector('[data-confirm-action="revoke-licence"]'));

        await waitFor(() => expect(within(dialog).getByText('This licence is already revoked.')).toBeInTheDocument());
        expect(reload).not.toHaveBeenCalled();
    });

    it('says when there are no licences', () => {
        render(<Licences licences={{ data: [], meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 } }} filters={{}} />);
        expect(screen.getByText('No licences yet')).toBeInTheDocument();
    });
});
