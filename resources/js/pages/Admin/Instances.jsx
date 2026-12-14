import { Link } from '@inertiajs/react';
import SiteLayout from '../../layouts/SiteLayout';
import Icon from '../../components/Icon';
import { StatusChip } from '../../components/Status';
import { EmptyState, PageHeader } from '../../components/Ui';
import { AdminTabs, FilterFlag, FilterSelect, Pager, Total, useAdminList } from '../../components/admin/Parts';
import { isStale, kindLabel, ownerState, versionsLabel } from '../../components/admin/instances';
import { timeAgo } from '../../lib/format';
import { instanceStatus } from '../../lib/statuses';

/**
 * The admin console's instances: every Fleetbase instance registered with the registry, most
 * recently seen first, with search and filters (applied by the server) and pages of 25.
 */
export default function Instances({ instances, filters = {} }) {
    const rows = instances?.data ?? [];
    const meta = instances?.meta ?? {};
    const staleDays = meta.stale_after_days ?? 30;
    const { search, setSearch, visit, onSearch, clear, filtered } = useAdminList('/admin/instances', filters);
    const now = new Date();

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
                        <FilterSelect label="Kind" name="kind" value={filters.kind} onChange={(kind) => visit({ kind })} options={[['self_hosted', 'Self-hosted'], ['cloud', 'Cloud']]} />
                        <FilterSelect label="Status" name="status" value={filters.status} onChange={(status) => visit({ status })} options={[['active', 'Active'], ['revoked', 'Revoked']]} />
                        <FilterFlag label={`Not seen for ${staleDays} days`} name="stale" checked={filters.stale} onChange={(stale) => visit({ stale })} />
                        <FilterSelect label="Host" name="placeholder" value={filters.placeholder} onChange={(placeholder) => visit({ placeholder })} options={[['0', 'Public hosts'], ['1', 'Placeholder hosts (localhost, .test)']]} />
                        <FilterFlag label="Owner not confirmed" name="unlinked" checked={filters.unlinked} onChange={(unlinked) => visit({ unlinked })} />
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
                                            <th scope="col">Owner</th>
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
                        <Pager meta={meta} onPage={(page) => visit({ page })} />
                    </section>

                    <Total meta={meta} noun="instance" filtered={filtered} rest=" registered" />
                </div>
            </div>
        </SiteLayout>
    );
}

function Row({ instance, staleDays, now, onOrganization }) {
    const status = instanceStatus(instance.status);
    const stale = isStale(instance, staleDays, now);
    const organization = instance.organization;
    const owner = ownerState(instance);

    return (
        <tr data-instance={instance.id}>
            <th scope="row">
                <Link href={`/admin/instances/${instance.id}`} className="col" style={{ gap: 2, color: 'var(--ink)' }}>
                    <span className="h4">{instance.name}</span>
                    <span className="xs muted mono">{instance.host ?? 'No host'}</span>
                </Link>
                {instance.placeholder_host && (
                    <span className="xs muted" style={{ display: 'inline-flex', alignItems: 'center', gap: 4 }} data-placeholder-host title="localhost, a .test or .local name, or a loopback address: a developer's machine or a CI run">
                        <Icon name="monitor" size={12} />
                        Placeholder host
                    </span>
                )}
            </th>
            <td>
                {organization ? (
                    <div className="col" style={{ gap: 2 }}>
                        <button type="button" className="link" style={{ border: 0, background: 'none', padding: 0, font: 'inherit', color: 'var(--accent)', cursor: 'pointer', textAlign: 'left' }} onClick={() => onOrganization(organization.slug)} title={`Only ${organization.name}’s instances`}>
                            {organization.name}
                        </button>
                        <span className="xs muted mono" data-organization-slug>
                            {organization.slug}
                        </span>
                    </div>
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
            <td>
                <StatusChip tone={owner.tone} icon={owner.icon} data-owner={instance.owner_status ?? 'confirmed'} {...(instance.linked === false ? { 'data-unlinked': true } : {})}>
                    {owner.label}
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
