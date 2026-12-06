import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import SiteLayout from '../../layouts/SiteLayout';
import Icon from '../../components/Icon';
import { StatusChip } from '../../components/Status';
import { EmptyState, PageHeader } from '../../components/Ui';
import { AdminTabs } from '../../components/admin/Parts';
import { isStale, kindLabel, query, versionsLabel } from '../../components/admin/instances';
import { plural, timeAgo } from '../../lib/format';
import { instanceStatus } from '../../lib/statuses';

/**
 * The admin console's instances: every Fleetbase instance registered with the registry, most
 * recently seen first, with search and filters (applied by the server) and pages of 25.
 */
export default function Instances({ instances, filters = {} }) {
    const rows = instances?.data ?? [];
    const meta = instances?.meta ?? {};
    const staleDays = meta.stale_after_days ?? 30;
    const [search, setSearch] = useState(filters.q ?? '');
    const filtered = Object.keys(filters).length > 0;
    const now = new Date();

    function visit(changes) {
        router.get('/admin/instances', query({ ...filters, q: search.trim(), page: null, ...changes }), { preserveScroll: true, preserveState: true });
    }

    function onSearch(event) {
        event.preventDefault();
        visit({});
    }

    function clear() {
        setSearch('');
        router.get('/admin/instances');
    }

    return (
        <SiteLayout title="Instances" section="admin">
            <div className="wrap page">
                <div className="stack-lg">
                    <PageHeader nav={<AdminTabs current="instances" />} title="Instances" description="Every Fleetbase instance registered with the registry, most recently seen first." />

                    <form className="card card-pad row wrapflex" style={{ gap: 12, alignItems: 'flex-end' }} onSubmit={onSearch} aria-label="Find instances">
                        <label className="field grow" style={{ minWidth: 220 }}>
                            <span className="label">Search</span>
                            <input type="search" className="input" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Name, host or inst_ id" data-filter="q" />
                        </label>
                        <label className="field">
                            <span className="label">Kind</span>
                            <select className="select" value={filters.kind ?? ''} onChange={(e) => visit({ kind: e.target.value })} data-filter="kind">
                                <option value="">Any</option>
                                <option value="self_hosted">Self-hosted</option>
                                <option value="cloud">Cloud</option>
                            </select>
                        </label>
                        <label className="field">
                            <span className="label">Status</span>
                            <select className="select" value={filters.status ?? ''} onChange={(e) => visit({ status: e.target.value })} data-filter="status">
                                <option value="">Any</option>
                                <option value="active">Active</option>
                                <option value="revoked">Revoked</option>
                            </select>
                        </label>
                        <label className="row" style={{ gap: 8, minHeight: 36 }}>
                            <input type="checkbox" checked={Boolean(filters.stale)} onChange={(e) => visit({ stale: e.target.checked ? '1' : null })} data-filter="stale" />
                            <span className="small">Not seen for {staleDays} days</span>
                        </label>
                        <button type="submit" className="btn">
                            Search
                        </button>
                    </form>

                    {filters.organization && (
                        <div className="row wrapflex" style={{ gap: 8 }}>
                            <span className="small muted">Organization</span>
                            <span className="tag mono" data-organization-filter>
                                {filters.organization}
                            </span>
                            <button type="button" className="btn btn-sm" onClick={() => visit({ organization: null })}>
                                Show every organization
                            </button>
                        </div>
                    )}

                    <section className="card" aria-label="Instances" data-instances>
                        {rows.length === 0 ? (
                            filtered ? (
                                <EmptyState
                                    icon="search"
                                    title="No instances match"
                                    actions={
                                        <button type="button" className="btn" onClick={clear}>
                                            Clear search and filters
                                        </button>
                                    }
                                >
                                    Nothing registered fits this search and these filters.
                                </EmptyState>
                            ) : (
                                <EmptyState icon="monitor" title="No instances yet">
                                    An instance appears here when someone connects a Fleetbase console to the registry.
                                </EmptyState>
                            )
                        ) : (
                            <div className="tbl-wrap">
                                <table className="tbl">
                                    <thead>
                                        <tr>
                                            <th scope="col">Instance</th>
                                            <th scope="col">Organization</th>
                                            <th scope="col">Kind</th>
                                            <th scope="col">Versions</th>
                                            <th scope="col" className="num">
                                                Extensions
                                            </th>
                                            <th scope="col">Status</th>
                                            <th scope="col">Last seen</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((instance) => (
                                            <Row key={instance.id} instance={instance} staleDays={staleDays} now={now} onOrganization={(slug) => visit({ organization: slug })} />
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                        {meta.last_page > 1 && (
                            <div className="card-body row between">
                                <button type="button" className="btn btn-sm" disabled={meta.current_page <= 1} onClick={() => visit({ page: meta.current_page - 1 })} data-page="previous">
                                    Previous
                                </button>
                                <span className="small muted">
                                    Page {meta.current_page} of {meta.last_page}
                                </span>
                                <button type="button" className="btn btn-sm" disabled={meta.current_page >= meta.last_page} onClick={() => visit({ page: meta.current_page + 1 })} data-page="next">
                                    Next
                                </button>
                            </div>
                        )}
                    </section>

                    {meta.total > 0 && (
                        <p className="small muted" data-total>
                            {plural(meta.total, 'instance')}
                            {filtered ? (meta.total === 1 ? ' matches' : ' match') : ' registered'}.
                        </p>
                    )}
                </div>
            </div>
        </SiteLayout>
    );
}

function Row({ instance, staleDays, now, onOrganization }) {
    const status = instanceStatus(instance.status);
    const stale = isStale(instance, staleDays, now);
    const organization = instance.organization;

    return (
        <tr data-instance={instance.id}>
            <th scope="row">
                <Link href={`/admin/instances/${instance.id}`} className="col" style={{ gap: 2, color: 'var(--ink)' }}>
                    <span className="h4">{instance.name}</span>
                    <span className="xs muted mono">{instance.host ?? 'No host'}</span>
                </Link>
            </th>
            <td>
                {organization ? (
                    <button type="button" className="link" style={{ border: 0, background: 'none', padding: 0, font: 'inherit', color: 'var(--accent)', cursor: 'pointer', textAlign: 'left' }} onClick={() => onOrganization(organization.slug)} title={`Only ${organization.name}’s instances`}>
                        {organization.name}
                    </button>
                ) : (
                    '—'
                )}
            </td>
            <td>
                <span className="tag">{kindLabel(instance)}</span>
            </td>
            <td className="small">{versionsLabel(instance)}</td>
            <td className="num">{instance.installs_count ?? 0}</td>
            <td>
                <StatusChip tone={status.tone} icon={status.icon} data-status={instance.status}>
                    {status.label}
                </StatusChip>
            </td>
            <td className="nowrap">
                {instance.last_seen_at ? timeAgo(instance.last_seen_at, now) : 'Never'}
                {stale && (
                    <span className="xs" style={{ display: 'inline-flex', alignItems: 'center', gap: 4, marginLeft: 8, color: 'var(--you)' }} data-stale>
                        <Icon name="clock" size={12} />
                        Stale
                    </span>
                )}
            </td>
        </tr>
    );
}
