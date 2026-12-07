import { useState } from 'react';
import { router } from '@inertiajs/react';
import SiteLayout from '../../layouts/SiteLayout';
import { StatusChip } from '../../components/Status';
import { EmptyState, PageHeader } from '../../components/Ui';
import { ActionDialog } from '../../components/admin/Actions';
import { AdminTabs, FilterSelect, OrganizationLink, Pager, Total, query } from '../../components/admin/Parts';
import { api } from '../../lib/api';
import { shortDate } from '../../lib/format';
import { LICENCE_KINDS, licenceStatus } from '../../lib/statuses';

const REVOKED_BECAUSE = { staff: 'Revoked by staff', refunded: 'Refunded', disputed: 'Payment disputed' };

/**
 * The admin console's licences: every licence in the registry, newest first, for one
 * organization or one extension when filtered. Staff revoke a licence (new installs and updates
 * stop; running instances keep their copy) or reinstate one.
 */
export default function Licences({ licences, filters = {} }) {
    const rows = licences?.data ?? [];
    const meta = licences?.meta ?? {};
    const filtered = Object.keys(filters).length > 0;
    const [dialog, setDialog] = useState(null);
    const licence = dialog?.licence;
    const what = licence ? `${licence.organization?.name ?? 'This organization'}’s licence for ${licence.extension?.name ?? 'this extension'}` : '';

    function visit(changes = {}) {
        router.get('/admin/licences', query({ ...filters, page: null, ...changes }), { preserveScroll: true, preserveState: true });
    }

    return (
        <SiteLayout title="Licences" section="admin">
            <div className="wrap page">
                <div className="stack-lg">
                    <PageHeader nav={<AdminTabs current="licences" />} title="Licences" description="Every licence in the registry, newest first: free, paid and access grants." />

                    <div className="card card-pad row wrapflex" style={{ gap: 12, alignItems: 'flex-end' }} role="group" aria-label="Filter licences">
                        <FilterSelect label="Kind" name="kind" value={filters.kind} onChange={(kind) => visit({ kind })} options={Object.entries(LICENCE_KINDS)} />
                        <FilterSelect label="Status" name="status" value={filters.status} onChange={(status) => visit({ status })} options={[['active', 'Active'], ['revoked', 'Revoked']]} />
                        {['organization', 'extension'].map(
                            (key) =>
                                filters[key] && (
                                    <div key={key} className="row wrapflex" style={{ gap: 8, minHeight: 36 }}>
                                        <span className="small muted">{key === 'organization' ? 'Organization' : 'Extension'}</span>
                                        <span className="tag mono" data-chip={key}>
                                            {filters[key]}
                                        </span>
                                        <button type="button" className="btn btn-sm" onClick={() => visit({ [key]: null })}>
                                            {key === 'organization' ? 'Show every organization' : 'Show every extension'}
                                        </button>
                                    </div>
                                ),
                        )}
                    </div>

                    <section className="card" aria-label="Licences" data-licences>
                        {rows.length === 0 ? (
                            <EmptyState
                                icon="search"
                                title={filtered ? 'No licences match' : 'No licences yet'}
                                actions={
                                    filtered && (
                                        <button type="button" className="btn" onClick={() => router.get('/admin/licences')}>
                                            Clear filters
                                        </button>
                                    )
                                }
                            >
                                {filtered ? 'No licence fits these filters.' : 'A licence appears here when an organization gets an extension.'}
                            </EmptyState>
                        ) : (
                            <div className="tbl-wrap">
                                <table className="tbl">
                                    <thead>
                                        <tr>
                                            <th scope="col">Extension</th>
                                            <th scope="col">Held by</th>
                                            <th scope="col">Kind</th>
                                            <th scope="col">Status</th>
                                            <th scope="col">Seats</th>
                                            <th scope="col">Since</th>
                                            <th scope="col">
                                                <span className="sr-only">Actions</span>
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((row) => {
                                            const status = licenceStatus(row.status);
                                            return (
                                                <tr key={row.id} data-licence={row.id}>
                                                    <th scope="row">
                                                        {row.extension ? (
                                                            <button type="button" className="link" style={LINK} onClick={() => visit({ extension: row.extension.slug })} title={`Only licences for ${row.extension.name}`}>
                                                                {row.extension.name}
                                                            </button>
                                                        ) : (
                                                            'Removed extension'
                                                        )}
                                                    </th>
                                                    <td>
                                                        <OrganizationLink organization={row.organization} />
                                                    </td>
                                                    <td>{LICENCE_KINDS[row.kind] ?? row.kind}</td>
                                                    <td>
                                                        <div className="col" style={{ gap: 2 }}>
                                                            <StatusChip tone={status.tone} icon={status.icon} data-status={row.status}>
                                                                {status.label}
                                                            </StatusChip>
                                                            {row.status === 'revoked' && row.revoked_reason && <span className="xs muted">{REVOKED_BECAUSE[row.revoked_reason] ?? row.revoked_reason}</span>}
                                                        </div>
                                                    </td>
                                                    <td>
                                                        {row.seats_used ?? 0}
                                                        {row.max_activations ? ` of ${row.max_activations}` : ''}
                                                    </td>
                                                    <td className="nowrap">{shortDate(row.created_at) || '—'}</td>
                                                    <td>
                                                        <div className="row" style={{ justifyContent: 'flex-end' }}>
                                                            {row.status === 'revoked' ? (
                                                                <button type="button" className="btn btn-sm" onClick={() => setDialog({ kind: 'reinstate', licence: row })} data-action="reinstate">
                                                                    Reinstate
                                                                </button>
                                                            ) : (
                                                                <button type="button" className="btn btn-sm btn-danger" onClick={() => setDialog({ kind: 'revoke', licence: row })} data-action="revoke">
                                                                    Revoke
                                                                </button>
                                                            )}
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                        )}
                        <Pager meta={meta} onPage={(page) => visit({ page })} />
                    </section>

                    <Total meta={meta} noun="licence" filtered={filtered} />
                </div>
            </div>

            <ActionDialog
                name="revoke-licence"
                open={dialog?.kind === 'revoke'}
                onClose={() => setDialog(null)}
                title="Revoke this licence?"
                submitLabel="Revoke licence"
                busyLabel="Revoking…"
                danger
                reason="required"
                reasonHelp="Recorded with the licence. The organization does not see it."
                request={({ reason }) => api.post(`/admin/licences/${licence.id}/revoke`, { reason })}
                success="The licence is revoked."
            >
                <p className="ink2">{what} stops working for new installs and updates. Instances that already run the extension keep their copy.</p>
            </ActionDialog>
            <ActionDialog
                name="reinstate-licence"
                open={dialog?.kind === 'reinstate'}
                onClose={() => setDialog(null)}
                title="Reinstate this licence?"
                submitLabel="Reinstate licence"
                busyLabel="Reinstating…"
                reason="optional"
                request={({ reason }) => api.post(`/admin/licences/${licence.id}/reinstate`, reason ? { reason } : {})}
                success="The licence is active again."
            >
                <p className="ink2">{what} works again for installs and updates.</p>
            </ActionDialog>
        </SiteLayout>
    );
}

const LINK = { border: 0, background: 'none', padding: 0, font: 'inherit', color: 'var(--accent)', cursor: 'pointer', textAlign: 'left' };
