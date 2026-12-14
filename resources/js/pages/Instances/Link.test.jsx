import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { router } from '@inertiajs/react';
import InstanceLink from './Link';
import { ApiError, api } from '../../lib/api';

vi.mock('../../lib/api', async () => {
    const actual = await vi.importActual('../../lib/api');
    return { ApiError: actual.ApiError, api: { post: vi.fn() } };
});

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    router: { visit: vi.fn(), reload: vi.fn() },
}));

vi.mock('../../components/account/AuthShell', () => ({
    default: ({ onSubmit, children }) => <form onSubmit={onSubmit}>{children}</form>,
}));

const open = {
    state: 'open',
    instance: { name: 'Acme production', host: 'fleet.acme.test' },
    email: 'admin@acme.test',
    name: 'Pat Admin',
    has_account: false,
    signed_in: false,
    signed_in_as_owner: false,
};

describe('InstanceLink', () => {
    beforeEach(() => {
        api.post.mockReset();
        router.visit.mockReset();
        router.reload.mockReset();
    });

    it('creates the account for an address that has none, then opens its organization', async () => {
        const user = userEvent.setup();
        api.post.mockResolvedValueOnce({ organization: { slug: 'acme-logistics-k3x9qz7a', name: 'Acme Logistics' } });
        render(<InstanceLink token="tok" claim={open} />);

        expect(screen.getByText('Acme production (fleet.acme.test)')).toBeInTheDocument();
        expect(screen.getByLabelText('Name')).toHaveValue('Pat Admin');

        await user.type(screen.getByLabelText('Password'), 'correct-horse-9');
        await user.click(screen.getByRole('button', { name: /Create account and confirm/ }));

        expect(api.post).toHaveBeenCalledWith('instance-claims/tok/account', { name: 'Pat Admin', password: 'correct-horse-9' });
        expect(router.visit).toHaveBeenCalledWith('/account/organizations/acme-logistics-k3x9qz7a', { replace: true });
    });

    it('asks for a password that meets the rule before sending anything', async () => {
        const user = userEvent.setup();
        render(<InstanceLink token="tok" claim={open} />);

        await user.type(screen.getByLabelText('Password'), 'short');
        await user.click(screen.getByRole('button', { name: /Create account and confirm/ }));

        expect(api.post).not.toHaveBeenCalled();
        expect(screen.getByText('Use at least 8 characters with letters and numbers.')).toBeInTheDocument();
    });

    it('confirms with one button when signed in as the account that has the address', async () => {
        const user = userEvent.setup();
        api.post.mockResolvedValueOnce({ organization: { slug: 'acme', name: 'Acme' } });
        render(<InstanceLink token="tok" claim={{ ...open, has_account: true, signed_in: true, signed_in_as_owner: true }} />);

        expect(screen.queryByLabelText('Password')).not.toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: /Confirm this install/ }));

        expect(api.post).toHaveBeenCalledWith('instance-claims/tok/confirm');
    });

    it('sends an address that has an account to sign in first', () => {
        render(<InstanceLink token="tok" claim={{ ...open, has_account: true }} />);

        expect(screen.getByRole('link', { name: /Sign in to confirm/ })).toHaveAttribute('href', '/sign-in?email=admin%40acme.test');
        expect(screen.queryByRole('button', { name: /Confirm this install/ })).not.toBeInTheDocument();
    });

    it('tells someone signed in to another account to switch', () => {
        render(<InstanceLink token="tok" claim={{ ...open, has_account: true, signed_in: true }} />);

        expect(screen.getByText(/You’re signed in to another account/)).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Sign in to confirm/ })).not.toBeInTheDocument();
    });

    it('declines with "This wasn’t me"', async () => {
        const user = userEvent.setup();
        api.post.mockResolvedValueOnce({ declined: true });
        render(<InstanceLink token="tok" claim={open} />);

        await user.click(screen.getByRole('button', { name: /This wasn’t me/ }));

        expect(api.post).toHaveBeenCalledWith('instance-claims/tok/decline');
        expect(await screen.findByText(/that install can’t email it again/)).toBeInTheDocument();
    });

    it('reloads when the link stopped working meanwhile, and shows a used link as such', async () => {
        const user = userEvent.setup();
        api.post.mockRejectedValueOnce(new ApiError(410, { errors: ['gone'], code: 'link_unavailable' }));
        const { unmount } = render(<InstanceLink token="tok" claim={{ ...open, has_account: true, signed_in: true, signed_in_as_owner: true }} />);

        await user.click(screen.getByRole('button', { name: /Confirm this install/ }));
        expect(router.reload).toHaveBeenCalled();
        unmount();

        render(<InstanceLink token="tok" claim={{ state: 'unavailable' }} />);
        expect(screen.getByRole('alert')).toHaveTextContent('It was already used, has expired, or was replaced by a newer one.');
    });
});
