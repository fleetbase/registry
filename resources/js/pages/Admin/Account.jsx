import { useState } from 'react';
import { Link, usePage } from '@inertiajs/react';
import SiteLayout from '../../layouts/SiteLayout';
import Icon from '../../components/Icon';
import { StatusChip } from '../../components/Status';
import { Note } from '../../components/Ui';
import { ActionDialog } from '../../components/admin/Actions';
import { Fact, History } from '../../components/admin/Parts';
import { api } from '../../lib/api';
import { dateTime, plural, shortDate } from '../../lib/format';
import { ROLES, accountStatus } from '../../lib/statuses';

const TOKEN_KINDS = { personal: 'Personal token', session: 'Website session', trusted: 'Trusted publishing' };

const TOKEN_STATUSES = {
    active: { tone: 'ok', icon: 'check', label: 'Active' },
    expired: { tone: 'idle', icon: 'clock', label: 'Expired' },
    revoked: { tone: 'idle', icon: 'ban', label: 'Revoked' },
};

/**
 * One account in the admin console: who it is and how to reach them, the organizations it
 * belongs to, its tokens (prefix and last four only) and its history. Opening it is recorded.
 * Staff suspend the account, lift a suspension and revoke a token from here.
 */
export default function Account({ account }) {
    const status = accountStatus(account.status);
    const organizations = account.organizations ?? [];
    const tokens = account.tokens ?? [];
    const now = new Date();
    const [dialog, setDialog] = useState(null);
    const me = usePage().props?.auth?.account?.id;
    const name = account.name ?? account.username ?? 'this account';

    return (
        <SiteLayout title={account.name ?? account.username ?? 'Account'} section="admin">
            <div className="wrap page">
                <div className="stack-lg">
                    <div className="row wrapflex" style={{ gap: 16, alignItems: 'flex-start' }}>
                        <Link href="/admin/accounts" className="icon-btn" aria-label="Back to accounts" style={{ border: '1px solid var(--line)' }}>
                            <Icon name="arrowLeft" />
                        </Link>
                        <div className="col grow" style={{ gap: 6, minWidth: 240 }}>
                            <div className="row wrapflex" style={{ gap: 10 }}>
                                <h1 className="h2">{account.name ?? account.username ?? account.id}</h1>
                                <StatusChip tone={status.tone} icon={status.icon} data-status={account.status}>
                                    {status.label}
                                </StatusChip>
                                {account.is_staff && (
                                    <StatusChip tone="wait" icon="shield" data-flag="staff">
                                        Staff
                                    </StatusChip>
                                )}
                            </div>
                            {account.username && <span className="small muted mono">@{account.username}</span>}
                        </div>
                        {account.status === 'suspended' ? (
                            <button type="button" className="btn" onClick={() => setDialog({ kind: 'unsuspend' })} data-action="unsuspend">
                                Lift suspension
                            </button>
                        ) : (
                            account.status !== 'removed' &&
                            !account.is_staff &&
                            account.id !== me && (
                                <button type="button" className="btn btn-danger" onClick={() => setDialog({ kind: 'suspend' })} data-action="suspend">
                                    Suspend account
                                </button>
                            )
                        )}
                    </div>

                    {account.status === 'suspended' && (
                        <Note tone="fail" data-suspension>
                            This account is suspended: it cannot sign in and its tokens do not work.
                            {account.suspension?.reason && ` Reason: ${account.suspension.reason}`}
                            {account.suspension?.at && ` (${shortDate(account.suspension.at)})`}
                        </Note>
                    )}
                    {account.status === 'removed' && <Note tone="info">This account was removed on {shortDate(account.removed_at)}.</Note>}

                    <section className="card card-pad" aria-label="Details">
                        <dl className="grid4" style={{ margin: 0, rowGap: 16 }}>
                            <Fact label="Email" data-fact="email">
                                {account.email ? <a href={`mailto:${account.email}`}>{account.email}</a> : '—'}
                            </Fact>
                            <Fact label="Email verified" data-fact="email_verified">
                                {account.email_verified ? shortDate(account.email_verified_at) || 'Yes' : 'No'}
                            </Fact>
                            <Fact label="GitHub">{account.github_login ?? 'Not connected'}</Fact>
                            <Fact label="Time zone">{account.timezone ?? '—'}</Fact>
                            <Fact label="Last sign-in" data-fact="last_login">
                                {account.last_login_at ? dateTime(account.last_login_at, now) : 'Never'}
                            </Fact>
                            <Fact label="Last address" data-fact="last_login_ip">
                                <span className="mono">{account.last_login_ip ?? '—'}</span>
                            </Fact>
                            <Fact label="Joined">{shortDate(account.created_at) || '—'}</Fact>
                            <Fact label="Id">
                                <span className="mono">{account.id}</span>
                            </Fact>
                        </dl>
                    </section>

                    <section className="card" aria-labelledby="h-organizations" data-section="organizations">
                        <div className="card-head row between wrapflex" style={{ gap: 12 }}>
                            <h2 id="h-organizations" className="h3">
                                Organizations
                            </h2>
                            <span className="small muted">{plural(account.organizations_count ?? organizations.length, 'organization')}</span>
                        </div>
                        {organizations.length === 0 ? (
                            <div className="card-body">
                                <p className="small muted">This account belongs to no organization.</p>
                            </div>
                        ) : (
                            <div className="tbl-wrap">
                                <table className="tbl">
                                    <thead>
                                        <tr>
                                            <th scope="col">Organization</th>
                                            <th scope="col">Type</th>
                                            <th scope="col">Role</th>
                                            <th scope="col">Joined</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {organizations.map((organization) => (
                                            <tr key={organization.id} data-organization={organization.slug}>
                                                <th scope="row">
                                                    <div className="row wrapflex" style={{ gap: 8 }}>
                                                        <Link href={`/admin/organizations/${organization.slug}`}>{organization.name}</Link>
                                                        {organization.is_staff && (
                                                            <StatusChip tone="wait" icon="shield" data-flag="staff">
                                                                Staff
                                                            </StatusChip>
                                                        )}
                                                    </div>
                                                </th>
                                                <td>
                                                    <span className="tag">{organization.is_personal ? 'Personal' : 'Team'}</span>
                                                </td>
                                                <td>{ROLES[organization.role]?.label ?? organization.role}</td>
                                                <td className="nowrap">{shortDate(organization.joined_at) || '—'}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </section>

                    <section className="card" aria-labelledby="h-tokens" data-section="tokens">
                        <div className="card-head row between wrapflex" style={{ gap: 12 }}>
                            <h2 id="h-tokens" className="h3">
                                Tokens and sessions
                            </h2>
                            <span className="small muted">Only the prefix and the last four characters are kept.</span>
                        </div>
                        {tokens.length === 0 ? (
                            <div className="card-body">
                                <p className="small muted">This account has no tokens or sessions.</p>
                            </div>
                        ) : (
                            <div className="tbl-wrap">
                                <table className="tbl">
                                    <thead>
                                        <tr>
                                            <th scope="col">Token</th>
                                            <th scope="col">Kind</th>
                                            <th scope="col">Scopes</th>
                                            <th scope="col">Status</th>
                                            <th scope="col">Last used</th>
                                            <th scope="col">
                                                <span className="sr-only">Actions</span>
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {tokens.map((token) => {
                                            const s = TOKEN_STATUSES[token.status] ?? TOKEN_STATUSES.active;
                                            return (
                                                <tr key={token.id} data-token={token.id}>
                                                    <th scope="row">
                                                        <div className="col" style={{ gap: 2 }}>
                                                            <span>{token.name ?? 'Unnamed'}</span>
                                                            <span className="xs muted mono">{token.masked}</span>
                                                        </div>
                                                    </th>
                                                    <td>
                                                        <div className="col" style={{ gap: 2 }}>
                                                            <span>{TOKEN_KINDS[token.kind] ?? token.kind}</span>
                                                            {token.organization && <span className="xs muted">for {token.organization.name}</span>}
                                                        </div>
                                                    </td>
                                                    <td className="small mono">{(token.scopes ?? []).join(', ') || '—'}</td>
                                                    <td>
                                                        <div className="col" style={{ gap: 2 }}>
                                                            <StatusChip tone={s.tone} icon={s.icon} data-status={token.status}>
                                                                {s.label}
                                                            </StatusChip>
                                                            {token.status === 'active' && token.expires_at && <span className="xs muted">until {shortDate(token.expires_at)}</span>}
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <div className="col" style={{ gap: 2 }}>
                                                            <span className="nowrap">{token.last_used_at ? dateTime(token.last_used_at, now) : 'Never'}</span>
                                                            {token.last_used_ip && <span className="xs muted mono">{token.last_used_ip}</span>}
                                                        </div>
                                                    </td>
                                                    <td>
                                                        {token.status === 'active' && (
                                                            <div className="row" style={{ justifyContent: 'flex-end' }}>
                                                                <button type="button" className="btn btn-sm btn-danger" onClick={() => setDialog({ kind: 'revoke-token', token })} data-action="revoke-token">
                                                                    Revoke
                                                                </button>
                                                            </div>
                                                        )}
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </section>

                    <History events={account.events ?? []} empty="Nothing recorded for this account." subject={account.id} />

                    <p className="xs muted">Opening an account is recorded in its history.</p>
                </div>
            </div>

            <ActionDialog
                name="suspend-account"
                open={dialog?.kind === 'suspend'}
                onClose={() => setDialog(null)}
                title={`Suspend ${name}?`}
                submitLabel="Suspend account"
                busyLabel="Suspending…"
                danger
                reason="required"
                reasonHelp="Recorded in the account’s history. The person does not see it."
                confirm={account.id}
                request={({ reason, confirm }) => api.post(`/admin/accounts/${account.id}/suspend`, { reason, confirm })}
                success={`${name} is suspended.`}
            >
                <p className="ink2">They are signed out everywhere and cannot sign in; their tokens stop working until the suspension is lifted. Their organizations, listings and instances are not changed.</p>
            </ActionDialog>
            <ActionDialog
                name="unsuspend-account"
                open={dialog?.kind === 'unsuspend'}
                onClose={() => setDialog(null)}
                title={`Lift ${name}’s suspension?`}
                submitLabel="Lift suspension"
                busyLabel="Lifting…"
                reason="required"
                reasonHelp="Recorded in the account’s history."
                request={({ reason }) => api.post(`/admin/accounts/${account.id}/unsuspend`, { reason })}
                success={`${name} can sign in again.`}
            >
                <p className="ink2">They can sign in again and their tokens work again.</p>
            </ActionDialog>
            <ActionDialog
                name="revoke-token"
                open={dialog?.kind === 'revoke-token'}
                onClose={() => setDialog(null)}
                title={`Revoke ${dialog?.token?.kind === 'session' ? 'this session' : 'this token'}?`}
                submitLabel={dialog?.token?.kind === 'session' ? 'Revoke session' : 'Revoke token'}
                busyLabel="Revoking…"
                danger
                reason="required"
                reasonHelp="Recorded in the account’s history."
                request={({ reason }) => api.post(`/admin/tokens/${dialog.token.id}/revoke`, { reason })}
                success={dialog?.token?.kind === 'session' ? 'The session is revoked.' : 'The token is revoked.'}
            >
                <p className="ink2">
                    <span className="mono">{dialog?.token?.masked}</span> {dialog?.token?.kind === 'session' ? 'is signed out at once.' : 'stops working at once. It cannot be brought back: the account creates a new one.'}
                </p>
            </ActionDialog>
        </SiteLayout>
    );
}
