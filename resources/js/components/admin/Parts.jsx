import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { StatusChip } from '../Status';
import { eventLabel } from './events';
import { dateTime, plural } from '../../lib/format';

const SELECTED = { background: 'var(--surface)', color: 'var(--ink)', boxShadow: 'var(--e1), 0 0 0 1px var(--line)' };

/** The admin console's sections. */
export const ADMIN_TABS = [
    { key: 'instances', href: '/admin/instances', label: 'Instances' },
    { key: 'organizations', href: '/admin/organizations', label: 'Organizations' },
    { key: 'accounts', href: '/admin/accounts', label: 'Accounts' },
    { key: 'extensions', href: '/admin/extensions', label: 'Extensions' },
    { key: 'licences', href: '/admin/licences', label: 'Licences' },
    { key: 'activity', href: '/admin/activity', label: 'Activity' },
];

export function AdminTabs({ current }) {
    return (
        <nav className="seg" aria-label="Admin console">
            {ADMIN_TABS.map((tab) => (
                <Link key={tab.key} href={tab.href} aria-current={tab.key === current ? 'page' : undefined} data-tab={tab.key} style={tab.key === current ? SELECTED : undefined}>
                    {tab.label}
                </Link>
            ))}
        </nav>
    );
}

/** A label and its value in a facts list. */
export function Fact({ label, children, ...rest }) {
    return (
        <div className="col" style={{ gap: 2, minWidth: 0 }} {...rest}>
            <dt className="xs muted">{label}</dt>
            <dd style={{ margin: 0, overflowWrap: 'anywhere' }}>{children}</dd>
        </div>
    );
}

/** Drop empty values from a query. */
export function query(values) {
    return Object.fromEntries(Object.entries(values).filter(([, value]) => value !== '' && value !== null && value !== undefined && value !== false));
}

/**
 * A list page's search box and filters. The server applies them: `visit(changes)` reloads the
 * list with the filters changed and from the first page.
 */
export function useAdminList(path, filters = {}) {
    const [search, setSearch] = useState(filters.q ?? '');

    function visit(changes = {}) {
        router.get(path, query({ ...filters, q: search.trim(), page: null, ...changes }), { preserveScroll: true, preserveState: true });
    }

    return {
        search,
        setSearch,
        visit,
        filtered: Object.keys(filters).length > 0,
        onSearch(event) {
            event.preventDefault();
            visit();
        },
        clear() {
            setSearch('');
            router.get(path);
        },
    };
}

/** Previous and Next under a list with more than one page. */
export function Pager({ meta = {}, onPage }) {
    if (!(meta.last_page > 1)) {
        return null;
    }
    return (
        <div className="card-body row between">
            <button type="button" className="btn btn-sm" disabled={meta.current_page <= 1} onClick={() => onPage(meta.current_page - 1)} data-page="previous">
                Previous
            </button>
            <span className="small muted">
                Page {meta.current_page} of {meta.last_page}
            </span>
            <button type="button" className="btn btn-sm" disabled={meta.current_page >= meta.last_page} onClick={() => onPage(meta.current_page + 1)} data-page="next">
                Next
            </button>
        </div>
    );
}

/** `61 instances registered.` or `1 instance matches.` under a list. */
export function Total({ meta = {}, noun, many, filtered, rest = '' }) {
    if (!(meta.total > 0)) {
        return null;
    }
    return (
        <p className="small muted" data-total>
            {plural(meta.total, noun, many)}
            {filtered ? (meta.total === 1 ? ' matches' : ' match') : rest}.
        </p>
    );
}

/** A select that filters a list. */
export function FilterSelect({ label, name, value, options, onChange }) {
    return (
        <label className="field">
            <span className="label">{label}</span>
            <select className="select" value={value ?? ''} onChange={(e) => onChange(e.target.value)} data-filter={name}>
                <option value="">Any</option>
                {options.map(([key, text]) => (
                    <option key={key} value={key}>
                        {text}
                    </option>
                ))}
            </select>
        </label>
    );
}

/** A checkbox that filters a list. */
export function FilterFlag({ label, name, checked, onChange }) {
    return (
        <label className="row" style={{ gap: 8, minHeight: 36 }}>
            <input type="checkbox" checked={Boolean(checked)} onChange={(e) => onChange(e.target.checked ? '1' : null)} data-filter={name} />
            <span className="small">{label}</span>
        </label>
    );
}

/** An organization's name, linked to its admin page. */
export function OrganizationLink({ organization, fallback = '—' }) {
    return organization ? <Link href={`/admin/organizations/${organization.slug}`}>{organization.name}</Link> : fallback;
}

/** The tags after an organization's name: personal, staff, verified, removed. */
export function OrganizationFlags({ organization }) {
    return (
        <>
            {organization.is_staff && (
                <StatusChip tone="wait" icon="shield" data-flag="staff">
                    Staff
                </StatusChip>
            )}
            {organization.is_verified && (
                <StatusChip tone="ok" icon="check" data-flag="verified">
                    Verified
                </StatusChip>
            )}
            {organization.self_registered && (
                <StatusChip tone={organization.unclaimed ? 'you' : 'idle'} icon={organization.unclaimed ? 'warning' : 'monitor'} data-flag={organization.unclaimed ? 'unclaimed' : 'self-registered'} title="Created when an instance registered itself with the registry">
                    {organization.unclaimed ? 'Unclaimed' : 'Self-registered'}
                </StatusChip>
            )}
            {organization.removed_at && (
                <StatusChip tone="idle" icon="minus" data-flag="removed">
                    Removed
                </StatusChip>
            )}
        </>
    );
}

/** A person's name, linked to their account in the admin console. */
export function PersonLink({ person, fallback = '—' }) {
    return person ? <Link href={`/admin/accounts/${person.id}`}>{person.name ?? (person.username ? `@${person.username}` : person.id)}</Link> : fallback;
}

/** The latest events about something: what happened, who did it and when. */
export function History({ events = [], empty, title = 'History', subject }) {
    const now = new Date();

    return (
        <section className="card" aria-labelledby="h-history" data-history>
            <div className="card-head row between wrapflex" style={{ gap: 12 }}>
                <h2 id="h-history" className="h3">
                    {title}
                </h2>
                {subject && events.length > 0 && (
                    <Link href={`/admin/activity?subject=${encodeURIComponent(subject)}`} className="small">
                        All activity
                    </Link>
                )}
            </div>
            <div className="card-body">
                {events.length === 0 ? (
                    <p className="small muted">{empty}</p>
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
    );
}
