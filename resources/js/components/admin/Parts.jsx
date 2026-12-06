import { Link } from '@inertiajs/react';

const SELECTED = { background: 'var(--surface)', color: 'var(--ink)', boxShadow: 'var(--e1), 0 0 0 1px var(--line)' };

/** The admin console's sections. */
export const ADMIN_TABS = [{ key: 'instances', href: '/admin/instances', label: 'Instances' }];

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
