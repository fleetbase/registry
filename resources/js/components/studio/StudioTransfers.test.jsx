import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

const { router, page, api } = vi.hoisted(() => ({
    router: { reload: vi.fn(), visit: vi.fn(), replace: vi.fn(), on: vi.fn(() => () => {}) },
    page: { props: {} },
    api: { get: vi.fn(), patch: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn(), upload: vi.fn() },
}));

vi.setConfig({ testTimeout: 30000 });

vi.mock('@inertiajs/react', () => ({
    router,
    usePage: () => page,
    Link: ({ href, children, ...rest }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
}));
vi.mock('../../layouts/SiteLayout', () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock('../../lib/api', () => ({ api }));

import TransferSection from './TransferSection';
import IncomingTransfers from './IncomingTransfers';
import StudioHistory from '../../pages/Studio/History';
import { acceptConsequences, guestPackages, offerConsequences, ownershipEntries } from './transfers';

const acme = { id: 'org_acme', slug: 'acme', name: 'Acme Logistics' };
const client = { id: 'org_client', slug: 'client-co', name: 'Client Co' };
const extension = { id: 'ext_1', slug: 'client-tools', name: 'Client Tools', status: 'published', visibility: 'private', organization: acme, created_at: '2026-10-01T00:00:00Z' };
const offer = (extra = {}) => ({
    id: 'xfer_1',
    status: 'pending',
    extension: { id: 'ext_1', slug: 'client-tools', name: 'Client Tools' },
    from: acme,
    to: client,
    by_staff: false,
    immediate: false,
    keep_access: false,
    note: null,
    packages: [
        { kind: 'composer', name: 'acme/client-tools-api', namespace: 'acme', namespace_moves: false },
        { kind: 'npm', name: '@acme/client-tools-engine', namespace: '@acme', namespace_moves: false },
    ],
    trusted_publishers: [],
    expires_at: '2026-12-20T00:00:00Z',
    decided_at: null,
    created_at: '2026-12-06T00:00:00Z',
    direction: 'incoming',
    can_accept: true,
    can_cancel: false,
    ...extra,
});

beforeEach(() => {
    page.props = { auth: { account: { organizations: [{ ...acme, role: 'owner', is_personal: false }] } } };
    Object.values(api).forEach((fn) => fn.mockReset());
    Object.values(router).forEach((fn) => fn.mockClear?.());
});

describe('transfer helpers', () => {
    it('says what an offer and an acceptance change', () => {
        expect(offerConsequences(extension, client).join(' ')).toContain('Acme Logistics loses access');
        expect(offerConsequences(extension, client, { keepAccess: true }).join(' ')).toContain('Acme Logistics keeps access');

        expect(guestPackages(offer()).map((item) => item.kind)).toEqual(['composer', 'npm']);
        const lines = acceptConsequences(offer({ trusted_publishers: [{ repository: 'acme/client-tools', workflow: 'release.yml' }] })).join(' ');
        expect(lines).toContain('The acme, @acme namespace stays with Acme Logistics');
        expect(lines).toContain('trusted publishers are removed');
        expect(lines).toContain('Fleetbase review');

        const moved = acceptConsequences(offer({ packages: [{ kind: 'npm', name: '@client-co/tools', namespace: '@client-co', namespace_moves: true }], keep_access: true }), { keepPublishers: true }).join(' ');
        expect(moved).not.toContain('namespace stays');
        expect(moved).toContain('Acme Logistics keeps access');
        expect(moved).not.toContain('trusted publishers');
    });

    it('turns accepted transfers into history entries, oldest first', () => {
        const entries = ownershipEntries([
            offer({ id: 'xfer_2', status: 'accepted', from: client, to: acme, immediate: true, note: 'Returned', decided_at: '2026-12-10T00:00:00Z' }),
            offer({ status: 'accepted', decided_at: '2026-12-07T00:00:00Z', decided_by: { name: 'Sam' } }),
            offer({ id: 'xfer_3', status: 'declined', decided_at: '2026-12-08T00:00:00Z' }),
        ]);
        expect(entries.map((entry) => entry.text)).toEqual(['Transferred from Acme Logistics to Client Co', 'Transferred from Client Co to Acme Logistics']);
        expect(entries[0].by).toEqual({ name: 'Sam' });
        expect(entries[1]).toMatchObject({ actor: 'staff', reason: 'Returned' });
    });
});

describe('Studio transfer section', () => {
    it('looks the organization up, confirms, then offers the listing', async () => {
        api.get.mockResolvedValue({ ...client, instances: null });
        api.post.mockResolvedValue(offer({ direction: 'outgoing', can_accept: false, can_cancel: true }));
        const { container } = render(<TransferSection extension={extension} transfer={{ pending: null, blockers: [], can_manage: true }} />);
        expect(container.querySelector('[data-transfer]').dataset.transfer).toBe('ready');

        const submit = screen.getByRole('button', { name: 'Transfer…' });
        expect(submit).toBeDisabled();
        fireEvent.change(screen.getByLabelText(/New owner/), { target: { value: ' client-co ' } });
        fireEvent.change(screen.getByLabelText(/Note/), { target: { value: 'Yours now' } });
        fireEvent.click(screen.getByRole('checkbox', { name: /keeps access/ }));
        fireEvent.click(submit);

        const dialog = await screen.findByRole('dialog', { name: 'Offer Client Tools to Client Co?' });
        expect(api.get).toHaveBeenCalledWith('/publisher/access/organizations/client-co');
        expect(api.post).not.toHaveBeenCalled();
        expect(within(dialog).getByText(/Acme Logistics keeps access to install it/)).toBeInTheDocument();

        fireEvent.click(within(dialog).getByRole('button', { name: 'Offer transfer' }));
        await waitFor(() => expect(api.post).toHaveBeenCalledWith('/publisher/extensions/client-tools/transfer', { organization: 'client-co', keep_access: true, note: 'Yours now' }));
        await waitFor(() => expect(router.reload).toHaveBeenCalledWith({ only: ['extension', 'transfer'] }));
    });

    it('says when no organization has that slug, and shows why the service refused', async () => {
        api.get.mockRejectedValueOnce({ status: 404, message: 'Organization not found.' });
        render(<TransferSection extension={extension} transfer={{ pending: null, blockers: [], can_manage: true }} />);

        fireEvent.change(screen.getByLabelText(/New owner/), { target: { value: 'nobody' } });
        fireEvent.click(screen.getByRole('button', { name: 'Transfer…' }));
        expect(await screen.findByText('No organization has that slug or ID.')).toBeInTheDocument();
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();

        api.get.mockResolvedValue({ ...client, instances: null });
        const refused = { status: 422, message: 'The package name is reserved.', fields: { organization: ['The package name @fleetbase/x is reserved for Fleetbase.'] }, field: (key) => (key === 'organization' ? 'The package name @fleetbase/x is reserved for Fleetbase.' : null) };
        api.post.mockRejectedValue(refused);
        fireEvent.change(screen.getByLabelText(/New owner/), { target: { value: 'client-co' } });
        fireEvent.click(screen.getByRole('button', { name: 'Transfer…' }));
        fireEvent.click(await screen.findByRole('button', { name: 'Offer transfer' }));
        expect(await screen.findByText('The package name @fleetbase/x is reserved for Fleetbase.')).toBeInTheDocument();
        expect(router.reload).not.toHaveBeenCalled();
    });

    it('shows the open offer with a way to cancel it', async () => {
        api.delete.mockResolvedValue(offer({ status: 'cancelled' }));
        const { container } = render(<TransferSection extension={extension} transfer={{ pending: offer({ direction: 'outgoing', can_accept: false, can_cancel: true, note: 'Yours now', keep_access: true }), blockers: [], can_manage: true }} />);

        const pending = container.querySelector('[data-transfer-pending]');
        expect(pending).toHaveTextContent('Offered to Client Co');
        expect(pending).toHaveTextContent('Acme Logistics keeps access afterwards');
        expect(pending).toHaveTextContent('Note: Yours now');
        expect(container.querySelector('[data-transfer-form]')).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'Cancel offer' }));
        await waitFor(() => expect(api.delete).toHaveBeenCalledWith('/publisher/extensions/client-tools/transfer'));
        await waitFor(() => expect(router.reload).toHaveBeenCalled());
    });

    it('lists what blocks a transfer instead of the form', () => {
        const { container } = render(<TransferSection extension={extension} transfer={{ pending: null, blockers: ['Client Tools is a paid listing; paid listings cannot be transferred yet.'], can_manage: true }} />);

        expect(container.querySelector('[data-transfer]').dataset.transfer).toBe('blocked');
        expect(container.querySelector('[data-transfer-blockers]')).toHaveTextContent('paid listings cannot be transferred yet');
        expect(container.querySelector('[data-transfer-form]')).toBeNull();
    });
});

describe('incoming transfers', () => {
    it('renders nothing without an offer the account can accept', () => {
        const { container } = render(<IncomingTransfers transfers={[offer({ direction: 'outgoing', can_accept: false })]} />);
        expect(container).toBeEmptyDOMElement();
    });

    it('accepts an offer after a confirmation, keeping trusted publishers only when ticked', async () => {
        api.post.mockResolvedValue(offer({ status: 'accepted' }));
        render(<IncomingTransfers transfers={[offer({ note: 'Yours now', trusted_publishers: [{ repository: 'acme/client-tools', workflow: 'release.yml' }] })]} />);

        expect(screen.getByText('Acme Logistics wants to transfer Client Tools to Client Co')).toBeInTheDocument();
        expect(screen.getByText('Note: Yours now')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Accept Client Tools' }));
        const dialog = screen.getByRole('dialog', { name: 'Accept Client Tools?' });
        expect(api.post).not.toHaveBeenCalled();
        expect(within(dialog).getByText(/trusted publishers are removed/)).toBeInTheDocument();
        expect(within(dialog).getByText('acme/client-tools · release.yml')).toBeInTheDocument();

        fireEvent.click(within(dialog).getByRole('checkbox', { name: 'Keep its trusted publishers' }));
        expect(within(dialog).getByText(/publish as you from now on/)).toBeInTheDocument();

        fireEvent.click(within(dialog).getByRole('button', { name: 'Accept transfer' }));
        await waitFor(() => expect(api.post).toHaveBeenCalledWith('/publisher/transfers/xfer_1/accept', { keep_trusted_publishers: true }));
        await waitFor(() => expect(router.reload).toHaveBeenCalled());
    });

    it('keeps the dialog open with the reason when accepting is refused, and declines', async () => {
        api.post.mockRejectedValueOnce({ status: 422, message: 'Refused.', field: (key) => (key === 'extension' ? 'Client Tools is a paid listing; paid listings cannot be transferred yet.' : null) });
        render(<IncomingTransfers transfers={[offer()]} />);

        fireEvent.click(screen.getByRole('button', { name: 'Accept Client Tools' }));
        fireEvent.click(screen.getByRole('button', { name: 'Accept transfer' }));
        expect(await screen.findByText(/paid listings cannot be transferred yet/)).toBeInTheDocument();
        expect(screen.getByRole('dialog')).toBeInTheDocument();
        expect(router.reload).not.toHaveBeenCalled();

        api.post.mockResolvedValue(offer({ status: 'declined' }));
        fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
        fireEvent.click(screen.getByRole('button', { name: 'Decline Client Tools' }));
        await waitFor(() => expect(api.post).toHaveBeenLastCalledWith('/publisher/transfers/xfer_1/decline', {}));
    });
});

describe('Studio history', () => {
    it('shows changes of owner above the releases, and hides them under a filter', () => {
        const transfers = [offer({ status: 'accepted', decided_at: '2026-12-07T00:00:00Z', decided_by: { name: 'Sam' } })];
        const { container } = render(<StudioHistory extension={{ ...extension, organization: client }} releases={[]} transfers={transfers} />);

        const ownership = container.querySelector('[data-history-ownership]');
        expect(ownership).toHaveTextContent('Transferred from Acme Logistics to Client Co');
        expect(ownership).toHaveTextContent('Sam');

        fireEvent.click(screen.getByRole('tab', { name: 'Uploads' }));
        expect(container.querySelector('[data-history-ownership]')).toBeNull();
    });

    it('has no ownership section for a listing that never changed owner', () => {
        const { container } = render(<StudioHistory extension={extension} releases={[]} />);
        expect(container.querySelector('[data-history-ownership]')).toBeNull();
    });
});
