import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import SiteLayout from '../../layouts/SiteLayout';
import { EmptyState, PageHeader } from '../../components/Ui';
import { AdminTabs, Pager, PersonLink, Total, query } from '../../components/admin/Parts';
import { eventLabel, eventSubject } from '../../components/admin/events';
import { dateTime, humanize } from '../../lib/format';

const KINDS = ['account', 'admin', 'organization', 'instance', 'extension', 'release', 'licence', 'grant', 'purchase', 'token'];

/** Where the admin console shows an event's subject, when it has a page for it. */
export function subjectHref(subject) {
    switch (subject?.type) {
        case 'acct':
            return `/admin/accounts/${subject.id}`;
        case 'org':
            return `/admin/organizations/${subject.slug ?? subject.id}`;
        case 'inst':
            return `/admin/instances/${subject.id}`;
        case 'ext':
            return `/admin/extensions?q=${encodeURIComponent(subject.id)}`;
        default:
            return null;
    }
}

/** `reason: Ships a miner · fields: name, subtitle` from an event's shown details. */
export function detailText(detail = {}) {
    return Object.entries(detail)
        .map(([key, value]) => `${humanize(key).toLowerCase()}: ${Array.isArray(value) ? value.join(', ') : value}`)
        .join(' · ');
}

/**
 * The admin console's activity: the registry's audit log, newest first. What happened, to what,
 * by whom and when; addresses, codes and payment ids are not shown.
 */
export default function Activity({ events, filters = {} }) {
    const rows = events?.data ?? [];
    const meta = events?.meta ?? {};
    const filtered = Object.keys(filters).length > 0;
    const [form, setForm] = useState({ subject: filters.subject ?? '', actor: filters.actor ?? '', from: filters.from ?? '', to: filters.to ?? '' });
    const now = new Date();

    function visit(changes = {}) {
        router.get('/admin/activity', query({ ...filters, ...trimmed(form), page: null, ...changes }), { preserveScroll: true, preserveState: true });
    }

    function only(changes) {
        setForm((current) => ({ ...current, ...changes }));
        visit(changes);
    }

    function onSubmit(event) {
        event.preventDefault();
        visit();
    }

    function clear() {
        setForm({ subject: '', actor: '', from: '', to: '' });
        router.get('/admin/activity');
    }

    const input = (name) => ({ value: form[name], onChange: (e) => setForm({ ...form, [name]: e.target.value }), 'data-filter': name });

    return (
        <SiteLayout title="Activity" section="admin">
            <div className="wrap page">
                <div className="stack-lg">
                    <PageHeader nav={<AdminTabs current="activity" />} title="Activity" description="What happened across the registry, newest first: who did what, to what, and when." />

                    <form className="card card-pad row wrapflex" style={{ gap: 12, alignItems: 'flex-end' }} onSubmit={onSubmit} aria-label="Filter activity">
                        <label className="field">
                            <span className="label">About</span>
                            <select className="select" value={KINDS.includes(filters.kind) ? filters.kind : ''} onChange={(e) => visit({ kind: e.target.value })} data-filter="kind">
                                <option value="">Anything</option>
                                {KINDS.map((kind) => (
                                    <option key={kind} value={kind}>
                                        {eventSubject(`${kind}.x`)}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="field grow" style={{ minWidth: 160 }}>
                            <span className="label">Subject id</span>
                            <input type="search" className="input mono" placeholder="acct_, org_, inst_, ext_…" {...input('subject')} />
                        </label>
                        <label className="field grow" style={{ minWidth: 160 }}>
                            <span className="label">Done by</span>
                            <input type="search" className="input mono" placeholder="acct_ id" {...input('actor')} />
                        </label>
                        <label className="field">
                            <span className="label">From</span>
                            <input type="date" className="input" {...input('from')} />
                        </label>
                        <label className="field">
                            <span className="label">To</span>
                            <input type="date" className="input" {...input('to')} />
                        </label>
                        <button type="submit" className="btn">
                            Filter
                        </button>
                    </form>

                    {filters.kind && !KINDS.includes(filters.kind) && (
                        <div className="row wrapflex" style={{ gap: 8 }}>
                            <span className="small muted">Only</span>
                            <span className="tag mono" data-kind-filter>
                                {filters.kind}
                            </span>
                            <button type="button" className="btn btn-sm" onClick={() => visit({ kind: null })}>
                                Show every kind
                            </button>
                        </div>
                    )}

                    <section className="card" aria-label="Activity" data-activity>
                        {rows.length === 0 ? (
                            <EmptyState
                                icon="search"
                                title={filtered ? 'Nothing matches' : 'Nothing recorded yet'}
                                actions={
                                    filtered && (
                                        <button type="button" className="btn" onClick={clear}>
                                            Clear filters
                                        </button>
                                    )
                                }
                            >
                                {filtered ? 'No event fits these filters.' : 'Events appear here as people use the registry.'}
                            </EmptyState>
                        ) : (
                            <div className="tbl-wrap">
                                <table className="tbl">
                                    <thead>
                                        <tr>
                                            <th scope="col">When</th>
                                            <th scope="col">What</th>
                                            <th scope="col">About</th>
                                            <th scope="col">By</th>
                                            <th scope="col">Details</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((event) => {
                                            const href = subjectHref(event.subject);
                                            const label = event.subject?.label ?? event.subject?.id;
                                            return (
                                                <tr key={event.id} data-event={event.kind}>
                                                    <td className="nowrap small">{dateTime(event.created_at, now)}</td>
                                                    <th scope="row">
                                                        <div className="col" style={{ gap: 2 }}>
                                                            <span>{eventLabel(event.kind)}</span>
                                                            <button type="button" className="xs muted mono" style={PLAIN} onClick={() => visit({ kind: event.kind })} title="Only events of this kind">
                                                                {event.kind}
                                                            </button>
                                                        </div>
                                                    </th>
                                                    <td>
                                                        <div className="col" style={{ gap: 2 }}>
                                                            <span className="xs muted">{eventSubject(event.kind)}</span>
                                                            {event.subject ? (
                                                                <span className="row wrapflex" style={{ gap: 8 }}>
                                                                    {href ? <Link href={href}>{label}</Link> : <span>{label}</span>}
                                                                    <button type="button" className="xs" style={{ ...PLAIN, color: 'var(--accent)' }} onClick={() => only({ subject: event.subject.id })} data-only-subject>
                                                                        Only this
                                                                    </button>
                                                                </span>
                                                            ) : (
                                                                '—'
                                                            )}
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <PersonLink person={event.actor} />
                                                    </td>
                                                    <td className="small" style={{ overflowWrap: 'anywhere', maxWidth: 320 }}>
                                                        {detailText(event.detail) || '—'}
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

                    <Total meta={meta} noun="event" filtered={filtered} />
                </div>
            </div>
        </SiteLayout>
    );
}

const PLAIN = { border: 0, background: 'none', padding: 0, font: 'inherit', cursor: 'pointer', textAlign: 'left' };

function trimmed(form) {
    return Object.fromEntries(Object.entries(form).map(([key, value]) => [key, value.trim()]));
}
