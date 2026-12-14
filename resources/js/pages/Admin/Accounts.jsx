import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import SiteLayout from '../../layouts/SiteLayout';
import { StatusChip } from '../../components/Status';
import { EmptyState, PageHeader } from '../../components/Ui';
import { AdminTabs, FilterFlag, FilterSelect, Pager, Total, useAdminList } from '../../components/admin/Parts';
import { api } from '../../lib/api';
import { shortDate, timeAgo } from '../../lib/format';
import { ACCOUNT_STATUSES, accountStatus } from '../../lib/statuses';

/**
 * The admin console's accounts: every person registered, newest first. Email addresses are
 * masked here and the search does not match them; typing a full address finds its account and
 * opens it, without the address reaching the page's URL.
 */
export default function Accounts({ accounts, filters = {} }) {
    const rows = accounts?.data ?? [];
    const meta = accounts?.meta ?? {};
    const { search, setSearch, visit, onSearch, clear, filtered } = useAdminList('/admin/accounts', filters);
    const [lookup, setLookup] = useState({ busy: false, error: null });
    const now = new Date();

    async function onSubmit(event) {
        const email = search.trim();

        if (!email.includes('@')) {
            setLookup({ busy: false, error: null });
            return onSearch(event);
        }

        event.preventDefault();
        setLookup({ busy: true, error: null });
        try {
            const found = await api.post('admin/accounts/lookup', { email });
            router.visit(`/admin/accounts/${found.id}`);
        } catch (error) {
            setLookup({ busy: false, error: error.field?.('email') ?? error.message });
        }
    }

    return (
        <SiteLayout title="Accounts" section="admin">
            <div className="wrap page">
                <div className="stack-lg">
                    <PageHeader nav={<AdminTabs current="accounts" />} title="Accounts" description="Everyone registered with the registry, newest first." />

                    <form className="card card-pad col" style={{ gap: 12 }} onSubmit={onSubmit} aria-label="Find accounts">
                        <div className="row wrapflex" style={{ gap: 12, alignItems: 'flex-end' }}>
                            <label className="field grow" style={{ minWidth: 220 }}>
                                <span className="label">Search</span>
                                <input type="search" className="input" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Name, username, acct_ id or a full email address" data-filter="q" />
                            </label>
                            <FilterSelect label="Status" name="status" value={filters.status} onChange={(status) => visit({ status })} options={Object.entries(ACCOUNT_STATUSES).map(([key, status]) => [key, status.label])} />
                            <FilterFlag label="Staff" name="staff" checked={filters.staff} onChange={(staff) => visit({ staff })} />
                            <button type="submit" className="btn" disabled={lookup.busy}>
                                Search
                            </button>
                        </div>
                        <p className="xs muted" style={{ margin: 0 }}>
                            A full email address opens the account that has it. Parts of an address are not searched.
                        </p>
                        {lookup.error && (
                            <p role="alert" className="small" style={{ margin: 0, color: 'var(--fail)' }} data-lookup-error>
                                {lookup.error}
                            </p>
                        )}
                    </form>

                    <section className="card" aria-label="Accounts" data-accounts>
                        {rows.length === 0 ? (
                            <EmptyState
                                icon="search"
                                title="No accounts match"
                                actions={
                                    filtered && (
                                        <button type="button" className="btn" onClick={clear}>
                                            Clear search and filters
                                        </button>
                                    )
                                }
                            >
                                No account fits this search and these filters.
                            </EmptyState>
                        ) : (
                            <div className="tbl-wrap">
                                <table className="tbl">
                                    <thead>
                                        <tr>
                                            <th scope="col">Account</th>
                                            <th scope="col">Email</th>
                                            <th scope="col">Status</th>
                                            <th scope="col" className="num">
                                                Organizations
                                            </th>
                                            <th scope="col">Last sign-in</th>
                                            <th scope="col">Joined</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((account) => {
                                            const status = accountStatus(account.status);
                                            return (
                                                <tr key={account.id} data-account={account.id}>
                                                    <th scope="row">
                                                        <div className="row wrapflex" style={{ gap: 8 }}>
                                                            <Link href={`/admin/accounts/${account.id}`} className="col" style={{ gap: 2, color: 'var(--ink)' }}>
                                                                <span className="h4">{account.name ?? account.username ?? account.id}</span>
                                                                {account.username && <span className="xs muted mono">@{account.username}</span>}
                                                            </Link>
                                                            {account.is_staff && (
                                                                <StatusChip tone="wait" icon="shield" data-flag="staff">
                                                                    Staff
                                                                </StatusChip>
                                                            )}
                                                        </div>
                                                    </th>
                                                    <td className="mono small">{account.email ?? '—'}</td>
                                                    <td>
                                                        <StatusChip tone={status.tone} icon={status.icon} data-status={account.status}>
                                                            {status.label}
                                                        </StatusChip>
                                                    </td>
                                                    <td className="num">{account.organizations_count ?? 0}</td>
                                                    <td className="nowrap">{account.last_login_at ? timeAgo(account.last_login_at, now) : 'Never'}</td>
                                                    <td className="nowrap">{shortDate(account.created_at) || '—'}</td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                        )}
                        <Pager meta={meta} onPage={(page) => visit({ page })} />
                    </section>

                    <Total meta={meta} noun="account" filtered={filtered} />
                </div>
            </div>
        </SiteLayout>
    );
}
