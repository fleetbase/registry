import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { StatusChip } from '../Status';
import { plural } from '../../lib/format';

const SELECTED = { background: 'var(--surface)', color: 'var(--ink)', boxShadow: 'var(--e1), 0 0 0 1px var(--line)' };

/** The admin console's sections. */
export const ADMIN_TABS = [
    { key: 'instances', href: '/admin/instances', label: 'Instances' },
    { key: 'organizations', href: '/admin/organizations', label: 'Organizations' },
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
            {organization.removed_at && (
                <StatusChip tone="idle" icon="minus" data-flag="removed">
                    Removed
                </StatusChip>
            )}
        </>
    );
}
