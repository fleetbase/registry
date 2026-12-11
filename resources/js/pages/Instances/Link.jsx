import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import AuthShell from '../../components/account/AuthShell';
import { PasswordMeter, passwordHelp, passwordStrength } from '../../components/account/password';
import Icon from '../../components/Icon';
import { Field, Note } from '../../components/Ui';
import { api } from '../../lib/api';

/**
 * Where the email to an instance's administrator leads (GET /instances/link/{token}). A Fleetbase
 * install registered itself and named this address; opening the link is the proof that the
 * person reads it. Three cases:
 *
 * - the address has no registry account: a name and a password create it, and it owns the
 *   install's organization (POST /v1/instance-claims/{token}/account);
 * - it has one and is signed in as it: one button (POST …/confirm);
 * - it has one and is not signed in as it: sign in first, then back here.
 *
 * "This wasn't me" (POST …/decline) ends the link and stops that install writing again.
 */
export default function InstanceLink({ token, claim }) {
    const [done, setDone] = useState(null);

    if (done === 'declined') {
        return (
            <Shell title="Thanks for telling us">
                <Note tone="ok">Nothing was created for your address, and that install can’t email it again.</Note>
                <Link href="/" className="btn">
                    Browse extensions
                </Link>
            </Shell>
        );
    }

    if (claim.state !== 'open') {
        return (
            <Shell title="This link can’t be used">
                <Note tone="you" role="alert">
                    It was already used, has expired, or was replaced by a newer one. Open the Extensions page of your Fleetbase console to send a new link.
                </Note>
                <Link href="/sign-in" className="btn">
                    Sign in
                </Link>
            </Shell>
        );
    }

    return <OpenClaim token={token} claim={claim} onDeclined={() => setDone('declined')} />;
}

function Shell({ title, onSubmit, children }) {
    return (
        <AuthShell title={title} labelledBy="h-instance-link" onSubmit={onSubmit ?? ((event) => event.preventDefault())}>
            <h1 id="h-instance-link" className="h2">
                {title}
            </h1>
            {children}
        </AuthShell>
    );
}

function OpenClaim({ token, claim, onDeclined }) {
    const [name, setName] = useState(claim.name ?? '');
    const [password, setPassword] = useState('');
    const [errors, setErrors] = useState({});
    const [failure, setFailure] = useState(null);
    const [busy, setBusy] = useState(false);
    const strength = passwordStrength(password);

    const install = claim.instance?.host ? `${claim.instance.name} (${claim.instance.host})` : claim.instance?.name;
    const signInHref = `/sign-in?email=${encodeURIComponent(claim.email)}`;
    const mode = !claim.has_account ? 'create' : claim.signed_in_as_owner ? 'confirm' : 'sign-in';

    function fail(error) {
        setBusy(false);
        if (error.status === 410) {
            router.reload();
        } else if (error.status === 409 && error.code === 'account_exists') {
            router.visit(signInHref);
        } else if (error.status === 422 && Object.keys(error.fields).length) {
            setErrors({ name: error.field('name'), password: error.field('password') });
        } else {
            setFailure(error.message);
        }
    }

    async function submit(event) {
        event.preventDefault();
        if (busy || mode === 'sign-in') {
            return;
        }
        setFailure(null);
        if (mode === 'create') {
            const next = {};
            if (!name.trim()) {
                next.name = 'Enter your name.';
            }
            if (strength.score < 2) {
                next.password = 'Use at least 8 characters with letters and numbers.';
            }
            setErrors(next);
            if (Object.keys(next).length) {
                return;
            }
        }
        setBusy(true);
        try {
            const result = mode === 'create' ? await api.post(`instance-claims/${token}/account`, { name: name.trim(), password }) : await api.post(`instance-claims/${token}/confirm`);
            router.visit(`/account/organizations/${result.organization.slug}`, { replace: true });
        } catch (error) {
            fail(error);
        }
    }

    async function decline() {
        setBusy(true);
        setFailure(null);
        try {
            await api.post(`instance-claims/${token}/decline`);
            onDeclined();
        } catch (error) {
            fail(error);
        }
    }

    return (
        <Shell title="Confirm your Fleetbase install" onSubmit={submit}>
            <p className="ink2">
                <strong>{install}</strong> registered with the Fleetbase registry and named <strong>{claim.email}</strong> as its administrator. Confirm it to manage its extensions, licences and purchases from your registry account.
            </p>

            {failure && (
                <Note tone="fail" role="alert">
                    {failure}
                </Note>
            )}

            {mode === 'create' && (
                <>
                    <Field label="Name" error={errors.name}>
                        {(id, aria) => <input id={id} {...aria} className={`input ${errors.name ? 'is-error' : ''}`} autoComplete="name" value={name} onChange={(event) => setName(event.target.value)} required />}
                    </Field>
                    <Field label="Password" error={errors.password} help={passwordHelp(strength)}>
                        {(id, aria) => (
                            <>
                                <input id={id} {...aria} className={`input ${errors.password ? 'is-error' : ''}`} type="password" autoComplete="new-password" value={password} onChange={(event) => setPassword(event.target.value)} required />
                                <PasswordMeter strength={strength} />
                            </>
                        )}
                    </Field>
                    <button type="submit" className="btn btn-primary btn-lg" disabled={busy} data-instance-link-submit>
                        {busy && <Icon name="spinner" spin />}
                        Create account and confirm
                    </button>
                    <p className="xs muted">Your registry account signs in with {claim.email} and this password.</p>
                </>
            )}

            {mode === 'confirm' && (
                <button type="submit" className="btn btn-primary btn-lg" disabled={busy} data-instance-link-submit>
                    {busy && <Icon name="spinner" spin />}
                    Confirm this install
                </button>
            )}

            {mode === 'sign-in' && (
                <>
                    <Note tone="info">
                        {claim.signed_in ? `You’re signed in to another account. Sign out, then sign in as ${claim.email} to confirm.` : `${claim.email} already has a registry account. Sign in to confirm.`}
                    </Note>
                    {!claim.signed_in && (
                        <Link href={signInHref} className="btn btn-primary btn-lg" data-instance-link-sign-in>
                            Sign in to confirm
                        </Link>
                    )}
                </>
            )}

            <button type="button" className="btn" disabled={busy} onClick={decline} data-instance-link-decline>
                This wasn’t me
            </button>
        </Shell>
    );
}
