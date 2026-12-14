import { humanize } from '../../lib/format';

/** What an event's subject is called, from the first part of its kind. */
const SUBJECTS = {
    account: 'Account',
    admin: 'Admin',
    extension: 'Extension',
    grant: 'Access grant',
    instance: 'Instance',
    licence: 'Licence',
    organization: 'Organization',
    purchase: 'Purchase',
    release: 'Release',
    token: 'Token',
};

const EVENTS = {
    'account.login': 'Signed in',
    'account.login_failed': 'Sign-in failed',
    'account.logout': 'Signed out',
    'account.registered': 'Registered',
    'account.suspended': 'Suspended by staff',
    'account.unsuspended': 'Suspension lifted by staff',
    'account.verified': 'Email verified',
    'admin.account_viewed': 'Opened by staff',
    'instance.registered': 'Registered',
    'instance.reinstated': 'Reinstated by staff',
    'instance.removed': 'Removed (placeholder host)',
    'instance.reregistered': 'Registered again',
    'instance.versions_reported': 'Reported new versions',
    'instance.revoked': 'Revoked by staff',
    'organization.renamed': 'Renamed',
    'organization.unverified': 'Verification removed',
    'organization.verified': 'Verified',
    'token.created': 'Token created',
    'token.revoked': 'Token revoked',
    'token.revoked_by_staff': 'Token revoked by staff',
};

/** `instance.registered` → `Registered`; kinds without a label read as their words. */
export function eventLabel(kind) {
    return EVENTS[kind] ?? humanize(String(kind ?? '').split('.').slice(1).join(' ') || String(kind ?? ''));
}

/** `instance.registered` → `Instance`. */
export function eventSubject(kind) {
    const key = String(kind ?? '').split('.')[0];
    return SUBJECTS[key] ?? humanize(key);
}
