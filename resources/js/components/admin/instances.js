import { humanize, toDate } from '../../lib/format';

const DAY = 24 * 60 * 60 * 1000;

/** Drop empty values from a query. */
export function query(values) {
    return Object.fromEntries(Object.entries(values).filter(([, value]) => value !== '' && value !== null && value !== undefined && value !== false));
}

/** `Fleetbase Cloud` for the platform instance, else `Cloud` or `Self-hosted`. */
export function kindLabel(instance) {
    if (instance?.is_platform) {
        return 'Fleetbase Cloud';
    }
    return instance?.kind === 'cloud' ? 'Cloud' : 'Self-hosted';
}

/** An instance that never called, or has not for `days` days. Revoked instances are not stale. */
export function isStale(instance, days = 30, now = new Date()) {
    if (!instance || instance.status !== 'active') {
        return false;
    }
    const seen = toDate(instance.last_seen_at);
    return !seen || now.getTime() - seen.getTime() > days * DAY;
}

/** `console 0.7.2 · API 1.6.0`, with what is known. */
export function versionsLabel(instance) {
    const parts = [instance?.console_version && `console ${instance.console_version}`, instance?.api_version && `API ${instance.api_version}`].filter(Boolean);
    return parts.length ? parts.join(' · ') : 'Not reported';
}

const EVENTS = {
    'instance.registered': 'Registered',
    'instance.reregistered': 'Registered again',
};

/** `instance.registered` → `Registered`; kinds without a label read as their words. */
export function eventLabel(kind) {
    return EVENTS[kind] ?? humanize(String(kind ?? '').split('.').pop());
}

const ACTIONS = {
    keep: { tone: 'ok', icon: 'check', label: 'Works as installed' },
    update: { tone: 'you', icon: 'alert', label: 'Needs an update' },
    downgrade: { tone: 'you', icon: 'alert', label: 'Needs an older release' },
    blocked: { tone: 'fail', icon: 'x', label: 'No release works' },
};

/** A compatibility row's action as a status chip. */
export function compatAction(action) {
    return ACTIONS[action] ?? { tone: 'idle', icon: 'minus', label: action ?? 'Unknown' };
}
