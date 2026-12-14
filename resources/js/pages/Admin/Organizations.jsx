import { Link } from '@inertiajs/react';
import SiteLayout from '../../layouts/SiteLayout';
import { EmptyState, PageHeader } from '../../components/Ui';
import { AdminTabs, FilterFlag, FilterSelect, OrganizationFlags, Pager, Total, useAdminList } from '../../components/admin/Parts';
import { shortDate } from '../../lib/format';

/**
 * The admin console's organizations: every publisher and buyer in the registry, newest first,
 * with search and filters (applied by the server) and pages of 25.
 */
export default function Organizations({ organizations, filters = {} }) {
    const rows = organizations?.data ?? [];
    const meta = organizations?.meta ?? {};
    const { search, setSearch, visit, onSearch, clear, filtered } = useAdminList('/admin/organizations', filters);

    return (
        <SiteLayout title="Organizations" section="admin">
            <div className="wrap page">
                <div className="stack-lg">
                    <PageHeader nav={<AdminTabs current="organizations" />} title="Organizations" description="Every organization in the registry, newest first: publishers, buyers and each person's own." />

                    <form className="card card-pad row wrapflex" style={{ gap: 12, alignItems: 'flex-end' }} onSubmit={onSearch} aria-label="Find organizations">
                        <label className="field grow" style={{ minWidth: 220 }}>
                            <span className="label">Search</span>
                            <input type="search" className="input" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Name, slug or org_ id" data-filter="q" />
                        </label>
                        <FilterSelect label="Type" name="type" value={filters.type} onChange={(type) => visit({ type })} options={[['team', 'Team'], ['personal', 'Personal']]} />
                        <FilterSelect label="Verified" name="verified" value={filters.verified} onChange={(verified) => visit({ verified })} options={[['1', 'Verified'], ['0', 'Not verified']]} />
                        <FilterFlag label="Publishers" name="publisher" checked={filters.publisher} onChange={(publisher) => visit({ publisher })} />
                        <FilterFlag label="Staff" name="staff" checked={filters.staff} onChange={(staff) => visit({ staff })} />
                        <FilterFlag label="Unclaimed (instance registered itself)" name="unclaimed" checked={filters.unclaimed} onChange={(unclaimed) => visit({ unclaimed })} />
                        <button type="submit" className="btn">
                            Search
                        </button>
                    </form>

                    <section className="card" aria-label="Organizations" data-organizations>
                        {rows.length === 0 ? (
                            <EmptyState
                                icon="search"
                                title="No organizations match"
                                actions={
                                    filtered && (
                                        <button type="button" className="btn" onClick={clear}>
                                            Clear search and filters
                                        </button>
                                    )
                                }
                            >
                                No organization fits this search and these filters.
                            </EmptyState>
                        ) : (
                            <div className="tbl-wrap">
                                <table className="tbl">
                                    <thead>
                                        <tr>
                                            <th scope="col">Organization</th>
                                            <th scope="col">Type</th>
                                            <th scope="col" className="num">
                                                Members
                                            </th>
                                            <th scope="col" className="num">
                                                Instances
                                            </th>
                                            <th scope="col" className="num">
                                                Extensions
                                            </th>
                                            <th scope="col" className="num">
                                                Licences
                                            </th>
                                            <th scope="col">Created</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((organization) => (
                                            <tr key={organization.id} data-organization={organization.slug}>
                                                <th scope="row">
                                                    <div className="row wrapflex" style={{ gap: 8 }}>
                                                        <Link href={`/admin/organizations/${organization.slug}`} className="col" style={{ gap: 2, color: 'var(--ink)' }}>
                                                            <span className="h4">{organization.name}</span>
                                                            <span className="xs muted mono">{organization.slug}</span>
                                                        </Link>
                                                        <OrganizationFlags organization={organization} />
                                                    </div>
                                                </th>
                                                <td>
                                                    <span className="tag">{organization.is_personal ? 'Personal' : 'Team'}</span>
                                                </td>
                                                <td className="num">{organization.members_count ?? 0}</td>
                                                <td className="num">{organization.instances_count ?? 0}</td>
                                                <td className="num">{organization.extensions_count ?? 0}</td>
                                                <td className="num">{organization.licences_count ?? 0}</td>
                                                <td className="nowrap">{shortDate(organization.created_at) || '—'}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                        <Pager meta={meta} onPage={(page) => visit({ page })} />
                    </section>

                    <Total meta={meta} noun="organization" filtered={filtered} />
                </div>
            </div>
        </SiteLayout>
    );
}
