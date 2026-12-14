import { useState } from 'react';
import { Link } from '@inertiajs/react';
import SiteLayout from '../../layouts/SiteLayout';
import Icon from '../../components/Icon';
import { ListingStatus, StatusChip, VisibilityChip } from '../../components/Status';
import { Note } from '../../components/Ui';
import { ActionDialog } from '../../components/admin/Actions';
import { Fact, OrganizationFlags, PersonLink } from '../../components/admin/Parts';
import { api } from '../../lib/api';
import { kindLabel, versionsLabel } from '../../components/admin/instances';
import { plural, shortDate, timeAgo } from '../../lib/format';
import { LICENCE_KINDS, ROLES, accountStatus, instanceStatus, licenceStatus, payoutStatus } from '../../lib/statuses';

/**
 * One organization in the admin console: what it is, its members (with the email addresses staff
 * contact them at), its instances, the extensions it publishes and the licences it holds.
 */
export default function Organization({ organization }) {
    const members = organization.members ?? [];
    const instances = organization.instances ?? [];
    const extensions = organization.extensions ?? [];
    const licences = organization.licences ?? [];
    const payouts = payoutStatus(organization.payout_status);
    const now = new Date();
    const [dialog, setDialog] = useState(null);

    return (
        <SiteLayout title={organization.name} section="admin">
            <div className="wrap page">
                <div className="stack-lg">
                    <div className="row wrapflex" style={{ gap: 16, alignItems: 'flex-start' }}>
                        <Link href="/admin/organizations" className="icon-btn" aria-label="Back to organizations" style={{ border: '1px solid var(--line)' }}>
                            <Icon name="arrowLeft" />
                        </Link>
                        <div className="col grow" style={{ gap: 6, minWidth: 240 }}>
                            <div className="row wrapflex" style={{ gap: 10 }}>
                                <h1 className="h2">{organization.name}</h1>
                                <span className="tag">{organization.is_personal ? 'Personal' : 'Team'}</span>
                                <OrganizationFlags organization={organization} />
                            </div>
                            <span className="small muted mono">{organization.slug}</span>
                        </div>
                        {!organization.removed_at &&
                            (organization.is_verified ? (
                                <button type="button" className="btn" onClick={() => setDialog('unverify')} data-action="unverify">
                                    Remove verification
                                </button>
                            ) : (
                                <button type="button" className="btn btn-primary" onClick={() => setDialog('verify')} data-action="verify">
                                    Verify
                                </button>
                            ))}
                    </div>

                    {organization.removed_at && <Note tone="info">This organization was removed on {shortDate(organization.removed_at)}.</Note>}

                    <section className="card card-pad" aria-label="Details">
                        <dl className="grid4" style={{ margin: 0, rowGap: 16 }}>
                            <Fact label="Created">{shortDate(organization.created_at) || '—'}</Fact>
                            <Fact label="Verified" data-fact="verified">
                                {organization.is_verified ? shortDate(organization.verified_at) || 'Yes' : 'No'}
                            </Fact>
                            <Fact label="Payouts" data-fact="payouts">
                                {organization.has_stripe_account ? (
                                    <StatusChip tone={payouts.tone} icon={payouts.icon}>
                                        {payouts.label}
                                    </StatusChip>
                                ) : (
                                    'No Stripe account'
                                )}
                            </Fact>
                            <Fact label="Website">
                                {organization.website ? (
                                    <a href={organization.website} rel="noreferrer noopener nofollow" target="_blank">
                                        {organization.website}
                                    </a>
                                ) : (
                                    '—'
                                )}
                            </Fact>
                            <Fact label="Id">
                                <span className="mono">{organization.id}</span>
                            </Fact>
                        </dl>
                    </section>

                    <Section id="members" title="Members" count={organization.members_count} noun="member" empty="This organization has no members." rows={members}>
                        <thead>
                            <tr>
                                <th scope="col">Member</th>
                                <th scope="col">Email</th>
                                <th scope="col">Role</th>
                                <th scope="col">Account</th>
                                <th scope="col">Joined</th>
                            </tr>
                        </thead>
                        <tbody>
                            {members.map((member) => {
                                const status = accountStatus(member.status);
                                return (
                                    <tr key={member.id} data-member={member.id}>
                                        <th scope="row">
                                            <div className="col" style={{ gap: 2 }}>
                                                <PersonLink person={member} />
                                                {member.username && <span className="xs muted mono">@{member.username}</span>}
                                            </div>
                                        </th>
                                        <td>{member.email ? <a href={`mailto:${member.email}`}>{member.email}</a> : '—'}</td>
                                        <td>{ROLES[member.role]?.label ?? member.role}</td>
                                        <td>
                                            <StatusChip tone={status.tone} icon={status.icon} data-status={member.status}>
                                                {status.label}
                                            </StatusChip>
                                        </td>
                                        <td className="nowrap">{shortDate(member.joined_at) || '—'}</td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </Section>

                    <Section id="instances" title="Instances" count={organization.instances_count} noun="instance" empty="This organization has not connected an instance." rows={instances}>
                        <thead>
                            <tr>
                                <th scope="col">Instance</th>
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
                            {instances.map((instance) => {
                                const status = instanceStatus(instance.status);
                                return (
                                    <tr key={instance.id} data-instance={instance.id}>
                                        <th scope="row">
                                            <Link href={`/admin/instances/${instance.id}`} className="col" style={{ gap: 2, color: 'var(--ink)' }}>
                                                <span className="h4">{instance.name}</span>
                                                <span className="xs muted mono">{instance.host ?? 'No host'}</span>
                                            </Link>
                                        </th>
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
                                        <td className="nowrap">{instance.last_seen_at ? timeAgo(instance.last_seen_at, now) : 'Never'}</td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </Section>

                    <Section id="extensions" title="Extensions it publishes" count={organization.extensions_count} noun="extension" empty="This organization has no listings." rows={extensions}>
                        <thead>
                            <tr>
                                <th scope="col">Extension</th>
                                <th scope="col">Status</th>
                                <th scope="col">Latest release</th>
                                <th scope="col" className="num">
                                    Installs
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {extensions.map((extension) => (
                                <tr key={extension.id} data-extension={extension.slug}>
                                    <th scope="row">
                                        <div className="col" style={{ gap: 2 }}>
                                            {extension.status === 'published' ? <Link href={`/extensions/${extension.slug}`}>{extension.name}</Link> : <span>{extension.name}</span>}
                                            <span className="xs muted mono">{extension.slug}</span>
                                        </div>
                                    </th>
                                    <td>
                                        <div className="row wrapflex" style={{ gap: 6 }}>
                                            <ListingStatus status={extension.status} />
                                            <VisibilityChip extension={extension} />
                                        </div>
                                    </td>
                                    <td className="mono">{extension.latest_version ?? '—'}</td>
                                    <td className="num">{extension.installs_count ?? 0}</td>
                                </tr>
                            ))}
                        </tbody>
                    </Section>

                    <Section id="licences" title="Licences it holds" count={organization.licences_count} noun="active licence" empty="This organization holds no licences." rows={licences}>
                        <thead>
                            <tr>
                                <th scope="col">Extension</th>
                                <th scope="col">Kind</th>
                                <th scope="col">Status</th>
                                <th scope="col">Seats</th>
                                <th scope="col">Since</th>
                            </tr>
                        </thead>
                        <tbody>
                            {licences.map((licence) => {
                                const status = licenceStatus(licence.status);
                                return (
                                    <tr key={licence.id} data-licence={licence.id}>
                                        <th scope="row">{licence.extension?.name ?? 'Removed extension'}</th>
                                        <td>{LICENCE_KINDS[licence.kind] ?? licence.kind}</td>
                                        <td>
                                            <StatusChip tone={status.tone} icon={status.icon} data-status={licence.status}>
                                                {status.label}
                                            </StatusChip>
                                        </td>
                                        <td>
                                            {licence.seats_used}
                                            {licence.max_activations ? ` of ${licence.max_activations}` : ''}
                                        </td>
                                        <td className="nowrap">{shortDate(licence.created_at) || '—'}</td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </Section>
                </div>
            </div>

            <ActionDialog
                name="verify-organization"
                open={dialog === 'verify'}
                onClose={() => setDialog(null)}
                title={`Verify ${organization.name}?`}
                submitLabel="Verify organization"
                busyLabel="Verifying…"
                reason="optional"
                reasonLabel="What was checked"
                request={({ reason }) => api.post(`/admin/organizations/${organization.id}/verify`, reason ? { reason } : {})}
                success={`${organization.name} is verified.`}
            >
                <p className="ink2">Its listings carry the verified mark in the catalog: Fleetbase has checked who this publisher is.</p>
            </ActionDialog>
            <ActionDialog
                name="unverify-organization"
                open={dialog === 'unverify'}
                onClose={() => setDialog(null)}
                title={`Remove ${organization.name}’s verification?`}
                submitLabel="Remove verification"
                busyLabel="Removing…"
                danger
                reason="required"
                reasonHelp="Recorded with the action. The organization does not see it."
                request={({ reason }) => api.post(`/admin/organizations/${organization.id}/unverify`, { reason })}
                success={`${organization.name} is no longer verified.`}
            >
                <p className="ink2">Its listings lose the verified mark in the catalog. Nothing else changes.</p>
            </ActionDialog>
        </SiteLayout>
    );
}

/** A titled table, or a line saying there is nothing in it. */
function Section({ id, title, count, noun, empty, rows, children }) {
    return (
        <section className="card" aria-labelledby={`h-${id}`} data-section={id}>
            <div className="card-head row between wrapflex" style={{ gap: 12 }}>
                <h2 id={`h-${id}`} className="h3">
                    {title}
                </h2>
                {count !== undefined && <span className="small muted">{plural(count ?? 0, noun)}</span>}
            </div>
            {rows.length === 0 ? (
                <div className="card-body">
                    <p className="small muted">{empty}</p>
                </div>
            ) : (
                <div className="tbl-wrap">
                    <table className="tbl">{children}</table>
                </div>
            )}
        </section>
    );
}
