import { useState } from 'react';
import { Link } from '@inertiajs/react';
import SiteLayout from '../../layouts/SiteLayout';
import Icon from '../../components/Icon';
import { StatusChip } from '../../components/Status';
import { Note } from '../../components/Ui';
import { Fact } from '../../components/admin/Parts';
import { compatAction, eventLabel, isStale, kindLabel } from '../../components/admin/instances';
import { api } from '../../lib/api';
import { dateTime, plural, shortDate, timeAgo } from '../../lib/format';
import { installStatus, instanceStatus } from '../../lib/statuses';

/**
 * One instance in the admin console: who it belongs to, its versions and when it last called,
 * the extensions installed on it, the licence seats it holds, its history, and a check of
 * whether its extensions would work on another Fleetbase version. Read-only.
 */
export default function Instance({ instance }) {
    const status = instanceStatus(instance.status);
    const organization = instance.organization;
    const installs = instance.installs ?? [];
    const activations = instance.activations ?? [];
    const events = instance.events ?? [];
    const now = new Date();

    return (
        <SiteLayout title={instance.name} section="admin">
            <div className="wrap page">
                <div className="stack-lg">
                    <div className="row wrapflex" style={{ gap: 16, alignItems: 'flex-start' }}>
                        <Link href="/admin/instances" className="icon-btn" aria-label="Back to instances" style={{ border: '1px solid var(--line)' }}>
                            <Icon name="arrowLeft" />
                        </Link>
                        <div className="col grow" style={{ gap: 6, minWidth: 240 }}>
                            <div className="row wrapflex" style={{ gap: 10 }}>
                                <h1 className="h2">{instance.name}</h1>
                                <StatusChip tone={status.tone} icon={status.icon} data-status={instance.status}>
                                    {status.label}
                                </StatusChip>
                                <span className="tag">{kindLabel(instance)}</span>
                            </div>
                            <span className="small muted mono">{instance.host ?? 'No host'}</span>
                        </div>
                    </div>

                    {instance.status !== 'active' && <Note tone="info">This instance is revoked: its token no longer works, so it cannot install, update or check licences.</Note>}
                    {isStale(instance, 30, now) && (
                        <Note tone="you" data-stale>
                            {instance.last_seen_at ? `This instance last called the registry ${timeAgo(instance.last_seen_at, now)}.` : 'This instance has never called the registry since it registered.'}
                        </Note>
                    )}
                    {instance.is_platform && <Note tone="info">The Fleetbase Cloud instance serves every cloud company. Each install below is for the company named beside it.</Note>}

                    <section className="card card-pad" aria-label="Details">
                        <dl className="grid4" style={{ margin: 0, rowGap: 16 }}>
                            <Fact label="Organization" data-fact="organization">
                                {organization ? <Link href={`/admin/instances?organization=${encodeURIComponent(organization.slug)}`}>{organization.name}</Link> : '—'}
                            </Fact>
                            <Fact label="Registered by" data-fact="registered_by">
                                {instance.registered_by?.name ?? instance.registered_by?.username ?? '—'}
                            </Fact>
                            <Fact label="Registered">{shortDate(instance.created_at) || '—'}</Fact>
                            <Fact label="Last seen" data-fact="last_seen">
                                {instance.last_seen_at ? dateTime(instance.last_seen_at, now) : 'Never'}
                            </Fact>
                            <Fact label="Console version">{instance.console_version ?? 'Not reported'}</Fact>
                            <Fact label="API version">{instance.api_version ?? 'Not reported'}</Fact>
                            <Fact label="Last address" data-fact="last_seen_ip">
                                <span className="mono">{instance.last_seen_ip ?? '—'}</span>
                            </Fact>
                            <Fact label="Id">
                                <span className="mono">{instance.id}</span>
                            </Fact>
                        </dl>
                    </section>

                    <section className="card" aria-labelledby="h-installs" data-installs>
                        <div className="card-head row between wrapflex" style={{ gap: 12 }}>
                            <h2 id="h-installs" className="h3">
                                Extensions on this instance
                            </h2>
                            <span className="small muted">{plural(instance.installs_count ?? 0, 'extension')} installed</span>
                        </div>
                        {installs.length === 0 ? (
                            <div className="card-body">
                                <p className="small muted">This instance has not reported an install.</p>
                            </div>
                        ) : (
                            <div className="tbl-wrap">
                                <table className="tbl">
                                    <thead>
                                        <tr>
                                            <th scope="col">Extension</th>
                                            <th scope="col">Version</th>
                                            <th scope="col">Status</th>
                                            {instance.is_platform && <th scope="col">For</th>}
                                            <th scope="col">Reported</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {installs.map((install) => {
                                            const s = installStatus(install.status);
                                            return (
                                                <tr key={install.id} data-install={install.extension?.slug}>
                                                    <th scope="row">{install.extension ? <Link href={`/extensions/${install.extension.slug}`}>{install.extension.name}</Link> : 'Removed extension'}</th>
                                                    <td className="mono">{install.release ?? '—'}</td>
                                                    <td>
                                                        <StatusChip tone={s.tone} icon={s.icon} data-status={install.status}>
                                                            {s.label}
                                                        </StatusChip>
                                                        {install.error && (
                                                            <div className="xs muted" style={{ marginTop: 4, maxWidth: 360, overflowWrap: 'anywhere' }}>
                                                                {install.error}
                                                            </div>
                                                        )}
                                                    </td>
                                                    {instance.is_platform && <td>{install.organization?.name ?? '—'}</td>}
                                                    <td className="nowrap">{shortDate(install.installed_at ?? install.created_at)}</td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </section>

                    <section className="card" aria-labelledby="h-seats" data-seats>
                        <div className="card-head row between wrapflex" style={{ gap: 12 }}>
                            <h2 id="h-seats" className="h3">
                                Licence seats
                            </h2>
                            <span className="small muted">{plural(instance.seats_count ?? 0, 'seat')} held</span>
                        </div>
                        {activations.length === 0 ? (
                            <div className="card-body">
                                <p className="small muted">This instance holds no licence seat.</p>
                            </div>
                        ) : (
                            <div className="tbl-wrap">
                                <table className="tbl">
                                    <thead>
                                        <tr>
                                            <th scope="col">Extension</th>
                                            <th scope="col">Licence</th>
                                            <th scope="col">Held by</th>
                                            <th scope="col">Version</th>
                                            <th scope="col">Since</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {activations.map((activation) => (
                                            <tr key={activation.id} data-seat={activation.extension?.slug}>
                                                <th scope="row">{activation.extension?.name ?? 'Removed extension'}</th>
                                                <td>
                                                    <span className="tag">{LICENCE_KINDS[activation.licence?.kind] ?? activation.licence?.kind ?? '—'}</span>
                                                    {activation.licence?.status === 'revoked' && (
                                                        <span className="xs" style={{ marginLeft: 8, color: 'var(--fail)' }}>
                                                            Revoked
                                                        </span>
                                                    )}
                                                </td>
                                                <td>{activation.licence?.organization?.name ?? '—'}</td>
                                                <td className="mono">{activation.release ?? '—'}</td>
                                                <td className="nowrap">{shortDate(activation.activated_at)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </section>

                    <UpgradeCheck instance={instance} />

                    <section className="card" aria-labelledby="h-history" data-history>
                        <div className="card-head">
                            <h2 id="h-history" className="h3">
                                History
                            </h2>
                        </div>
                        <div className="card-body">
                            {events.length === 0 ? (
                                <p className="small muted">Nothing recorded for this instance.</p>
                            ) : (
                                <ul role="list" className="stack" style={{ listStyle: 'none', margin: 0, padding: 0 }}>
                                    {events.map((event) => (
                                        <li key={event.id} className="row between wrapflex" style={{ gap: 12 }} data-event={event.kind}>
                                            <span>
                                                {eventLabel(event.kind)}
                                                {event.actor?.name && <span className="muted"> by {event.actor.name}</span>}
                                            </span>
                                            <span className="small muted nowrap">{dateTime(event.created_at, now)}</span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    </section>
                </div>
            </div>
        </SiteLayout>
    );
}

const LICENCE_KINDS = { free: 'Free', paid: 'Paid', grant: 'Access grant' };

/**
 * Would the extensions on this instance work on another Fleetbase version? Asks the registry
 * (`admin/instances/{id}/compatibility`) for a console and API version and lists each extension.
 */
function UpgradeCheck({ instance }) {
    const [consoleVersion, setConsoleVersion] = useState('');
    const [apiVersion, setApiVersion] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);
    const [report, setReport] = useState(null);

    async function check(event) {
        event.preventDefault();
        if (!consoleVersion.trim() && !apiVersion.trim()) {
            setError('Enter a console version, an API version, or both.');
            return;
        }
        setBusy(true);
        setError(null);
        try {
            const params = {};
            if (consoleVersion.trim()) {
                params.console = consoleVersion.trim();
            }
            if (apiVersion.trim()) {
                params.api = apiVersion.trim();
            }
            setReport(await api.get(`admin/instances/${instance.id}/compatibility`, params));
        } catch (failure) {
            setReport(null);
            setError(failure.fields ? (Object.values(failure.fields)[0]?.[0] ?? failure.message) : failure.message);
        } finally {
            setBusy(false);
        }
    }

    const rows = report?.data ?? [];

    return (
        <section className="card" aria-labelledby="h-upgrade" data-upgrade>
            <div className="card-head">
                <h2 id="h-upgrade" className="h3">
                    Check an upgrade
                </h2>
            </div>
            <div className="card-body stack">
                <p className="small muted">Would the extensions on this instance work on another Fleetbase version?</p>
                <form className="row wrapflex" style={{ gap: 12, alignItems: 'flex-end' }} onSubmit={check}>
                    <label className="field">
                        <span className="label">Console version</span>
                        <input className="input" value={consoleVersion} onChange={(e) => setConsoleVersion(e.target.value)} placeholder={instance.console_version ?? '0.8.1'} inputMode="decimal" data-upgrade-console />
                    </label>
                    <label className="field">
                        <span className="label">API version</span>
                        <input className="input" value={apiVersion} onChange={(e) => setApiVersion(e.target.value)} placeholder={instance.api_version ?? '1.7.0'} inputMode="decimal" data-upgrade-api />
                    </label>
                    <button type="submit" className="btn" disabled={busy}>
                        {busy ? 'Checking…' : 'Check'}
                    </button>
                </form>
                {error && (
                    <Note tone="fail" role="alert">
                        {error}
                    </Note>
                )}
                {report && rows.length === 0 && <p className="small muted">Nothing is installed on this instance, so nothing blocks the upgrade.</p>}
                {report && rows.length > 0 && (
                    <>
                        <Note tone={report.meta?.compatible ? 'ok' : 'fail'} data-upgrade-result={report.meta?.compatible ? 'ok' : 'blocked'}>
                            {report.meta?.compatible
                                ? `Nothing blocks this upgrade.${report.meta?.updates_required ? ` ${plural(report.meta.updates_required, 'extension needs', 'extensions need')} a different release.` : ''}`
                                : `${plural(report.meta?.blocking ?? 0, 'extension has', 'extensions have')} no release that works on this version.`}
                        </Note>
                        <div className="tbl-wrap">
                            <table className="tbl">
                                <thead>
                                    <tr>
                                        <th scope="col">Extension</th>
                                        <th scope="col">Installed</th>
                                        <th scope="col">Result</th>
                                        <th scope="col">Release to use</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {rows.map((row) => {
                                        const action = compatAction(row.action);
                                        return (
                                            <tr key={row.extension?.id ?? row.extension?.slug} data-upgrade-row={row.extension?.slug}>
                                                <th scope="row">{row.extension?.name ?? row.extension?.slug}</th>
                                                <td className="mono">{row.installed?.version ?? '—'}</td>
                                                <td>
                                                    <StatusChip tone={action.tone} icon={action.icon} data-action={row.action}>
                                                        {action.label}
                                                    </StatusChip>
                                                </td>
                                                <td className="mono">{row.action === 'keep' ? (row.installed?.version ?? '—') : (row.compatible?.version ?? '—')}</td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    </>
                )}
            </div>
        </section>
    );
}
