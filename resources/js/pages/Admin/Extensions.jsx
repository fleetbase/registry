import { useState } from 'react';
import { Link } from '@inertiajs/react';
import SiteLayout from '../../layouts/SiteLayout';
import { ListingStatus, StatusChip, VisibilityChip } from '../../components/Status';
import { EmptyState, PageHeader } from '../../components/Ui';
import { AdminTabs, FilterFlag, FilterSelect, OrganizationLink, Pager, Total, useAdminList } from '../../components/admin/Parts';
import { LiftDialog, SuspendDialog, useAction } from '../../components/review/Parts';
import { api } from '../../lib/api';
import { shortDate } from '../../lib/format';
import { LISTING_STATUSES } from '../../lib/statuses';

/**
 * The admin console's extensions: every listing in the registry whatever its status or
 * visibility, newest first. Staff suspend a listing, lift a suspension and feature a published
 * listing from here.
 */
export default function Extensions({ extensions, filters = {} }) {
    const rows = extensions?.data ?? [];
    const meta = extensions?.meta ?? {};
    const { search, setSearch, visit, onSearch, clear, filtered } = useAdminList('/admin/extensions', filters);
    const [dialog, setDialog] = useState(null);
    const { run, busy } = useAction();

    function feature(extension, featured) {
        run(() => api.put(`/admin/extensions/${extension.slug}/featured`, { featured }), { success: featured ? `${extension.name} is featured.` : `${extension.name} is no longer featured.` });
    }

    return (
        <SiteLayout title="Extensions" section="admin">
            <div className="wrap page">
                <div className="stack-lg">
                    <PageHeader nav={<AdminTabs current="extensions" />} title="Extensions" description="Every listing in the registry, newest first: drafts, private and suspended listings included." />

                    <form className="card card-pad row wrapflex" style={{ gap: 12, alignItems: 'flex-end' }} onSubmit={onSearch} aria-label="Find extensions">
                        <label className="field grow" style={{ minWidth: 220 }}>
                            <span className="label">Search</span>
                            <input type="search" className="input" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Name, slug or ext_ id" data-filter="q" />
                        </label>
                        <FilterSelect label="Status" name="status" value={filters.status} onChange={(status) => visit({ status })} options={Object.entries(LISTING_STATUSES).map(([key, status]) => [key, status.label])} />
                        <FilterSelect label="Visibility" name="visibility" value={filters.visibility} onChange={(visibility) => visit({ visibility })} options={[['public', 'Public'], ['private', 'Private']]} />
                        <FilterFlag label="Featured" name="featured" checked={filters.featured} onChange={(featured) => visit({ featured })} />
                        <button type="submit" className="btn">
                            Search
                        </button>
                    </form>

                    {filters.organization && (
                        <div className="row wrapflex" style={{ gap: 8 }}>
                            <span className="small muted">Publisher</span>
                            <span className="tag mono" data-organization-filter>
                                {filters.organization}
                            </span>
                            <button type="button" className="btn btn-sm" onClick={() => visit({ organization: null })}>
                                Show every publisher
                            </button>
                        </div>
                    )}

                    <section className="card" aria-label="Extensions" data-extensions>
                        {rows.length === 0 ? (
                            <EmptyState
                                icon="search"
                                title="No extensions match"
                                actions={
                                    filtered && (
                                        <button type="button" className="btn" onClick={clear}>
                                            Clear search and filters
                                        </button>
                                    )
                                }
                            >
                                No listing fits this search and these filters.
                            </EmptyState>
                        ) : (
                            <div className="tbl-wrap">
                                <table className="tbl">
                                    <thead>
                                        <tr>
                                            <th scope="col">Extension</th>
                                            <th scope="col">Publisher</th>
                                            <th scope="col">Status</th>
                                            <th scope="col">Latest</th>
                                            <th scope="col" className="num">
                                                Installs
                                            </th>
                                            <th scope="col" className="num">
                                                Licences
                                            </th>
                                            <th scope="col">Created</th>
                                            <th scope="col">
                                                <span className="sr-only">Actions</span>
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((extension) => (
                                            <tr key={extension.id} data-extension={extension.slug}>
                                                <th scope="row">
                                                    <div className="col" style={{ gap: 2 }}>
                                                        {extension.status === 'published' && !extension.removed_at ? (
                                                            <Link href={`/extensions/${extension.slug}`} className="h4" style={{ color: 'var(--ink)' }}>
                                                                {extension.name}
                                                            </Link>
                                                        ) : (
                                                            <span className="h4">{extension.name}</span>
                                                        )}
                                                        <span className="xs muted mono">{extension.slug}</span>
                                                    </div>
                                                </th>
                                                <td>
                                                    <OrganizationLink organization={extension.organization} />
                                                </td>
                                                <td>
                                                    <div className="col" style={{ gap: 4 }}>
                                                        <div className="row wrapflex" style={{ gap: 6 }}>
                                                            <ListingStatus status={extension.status} />
                                                            <VisibilityChip extension={extension} />
                                                            {extension.is_featured && (
                                                                <StatusChip tone="ok" icon="star" data-flag="featured">
                                                                    Featured
                                                                </StatusChip>
                                                            )}
                                                            {extension.removed_at && (
                                                                <StatusChip tone="idle" icon="minus" data-flag="removed">
                                                                    Removed
                                                                </StatusChip>
                                                            )}
                                                        </div>
                                                        {extension.suspension_reason && <span className="xs muted">{extension.suspension_reason}</span>}
                                                    </div>
                                                </td>
                                                <td className="mono">{extension.latest_version ?? '—'}</td>
                                                <td className="num">{extension.installs_count ?? 0}</td>
                                                <td className="num">{extension.licences_count ? <Link href={`/admin/licences?extension=${encodeURIComponent(extension.slug)}`}>{extension.licences_count}</Link> : 0}</td>
                                                <td className="nowrap">{shortDate(extension.created_at) || '—'}</td>
                                                <td>
                                                    {!extension.removed_at && (
                                                        <div className="row" style={{ gap: 6, justifyContent: 'flex-end' }}>
                                                            {extension.status === 'published' && (
                                                                <button type="button" className="btn btn-sm" disabled={busy} onClick={() => feature(extension, !extension.is_featured)} data-action="feature">
                                                                    {extension.is_featured ? 'Stop featuring' : 'Feature'}
                                                                </button>
                                                            )}
                                                            {extension.status === 'suspended' ? (
                                                                <button type="button" className="btn btn-sm" onClick={() => setDialog({ kind: 'lift', extension })} data-action="lift">
                                                                    Lift suspension
                                                                </button>
                                                            ) : (
                                                                <button type="button" className="btn btn-sm btn-danger" onClick={() => setDialog({ kind: 'suspend', extension })} data-action="suspend">
                                                                    Suspend
                                                                </button>
                                                            )}
                                                        </div>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                        <Pager meta={meta} onPage={(page) => visit({ page })} />
                    </section>

                    <Total meta={meta} noun="listing" filtered={filtered} />
                </div>
            </div>

            <SuspendDialog open={dialog?.kind === 'suspend'} extension={dialog?.extension} onClose={() => setDialog(null)} />
            <LiftDialog open={dialog?.kind === 'lift'} extension={dialog?.extension} onClose={() => setDialog(null)} />
        </SiteLayout>
    );
}
