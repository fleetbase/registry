/**
 * Status vocabulary from the design: five families, each an icon and a word. `tone` maps to the
 * .st-* chip classes: ok (done), wait (with Fleetbase), you (your move), fail, idle (inactive).
 */
export const RELEASE_STATUSES = {
    uploaded: { tone: 'you', icon: 'arrowUp', label: 'Ready to submit', hint: 'Checks passed. Submit when the listing is ready.' },
    checking: { tone: 'wait', icon: 'spinner', label: 'Checking', hint: 'Automatic checks are running.' },
    failed_checks: { tone: 'fail', icon: 'x', label: 'Checks failed', hint: 'Fix and upload the same version again.' },
    submitted: { tone: 'wait', icon: 'clock', label: 'Waiting for review', hint: 'In the queue. Nothing to do.' },
    in_review: { tone: 'wait', icon: 'eye', label: 'In review', hint: 'A reviewer has it open.' },
    approved: { tone: 'wait', icon: 'check', label: 'Approved, publishing', hint: 'Approved. Goes live when Fleetbase publishes.' },
    rejected: { tone: 'fail', icon: 'x', label: 'Changes requested', hint: 'Read the reasons, fix, resubmit.' },
    published: { tone: 'ok', icon: 'check', label: 'Live', hint: 'Available to install.' },
    yanked: { tone: 'idle', icon: 'minus', label: 'Yanked', hint: 'Hidden from new installs; lockfiles still work.' },
};

export const LISTING_STATUSES = {
    draft: { tone: 'idle', icon: 'pencil', label: 'Draft' },
    in_review: { tone: 'wait', icon: 'eye', label: 'In review' },
    approved: { tone: 'wait', icon: 'check', label: 'Approved' },
    rejected: { tone: 'fail', icon: 'x', label: 'Changes requested' },
    published: { tone: 'ok', icon: 'check', label: 'Published' },
    unpublished: { tone: 'idle', icon: 'minus', label: 'Unpublished' },
    suspended: { tone: 'fail', icon: 'ban', label: 'Suspended' },
};

/** The automated checks, in the order the service runs them. */
export const CHECKS = {
    manifest: { label: 'Extension details', description: 'extension.json is complete and valid' },
    compat: { label: 'Compatibility', description: 'the supported Fleetbase versions are readable' },
    package_names: { label: 'Names', description: 'the files match the listing' },
    version: { label: 'Version', description: 'newer than every earlier release' },
    size: { label: 'Size', description: 'within the size limits' },
    archive: { label: 'File safety', description: 'nothing unsafe in the files' },
    secrets_scan: { label: 'Secrets scan', description: 'no passwords or keys left in the files' },
    dist: { label: 'Ready-built files', description: 'valid, when included' },
};

/** Releases still moving through the pipeline. */
export const OPEN_RELEASE_STATUSES = ['uploaded', 'checking', 'failed_checks', 'submitted', 'in_review', 'approved', 'rejected'];

export const HOSTINGS = {
    both: 'Cloud and self-hosted',
    cloud: 'Fleetbase Cloud only',
    self_hosted: 'Self-hosted only',
};

export const ROLES = {
    owner: { label: 'Owner', description: 'Everything, including roles' },
    admin: { label: 'Admin', description: 'Members, listings, releases' },
    publisher: { label: 'Publisher', description: 'Listings and releases' },
    billing: { label: 'Billing', description: 'Payouts and purchases' },
    member: { label: 'Member', description: 'Read only' },
};

export const TOKEN_SCOPES = {
    publish: { label: 'Publish', description: 'flb publish: create listings, upload releases, submit' },
    install: { label: 'Install', description: 'Install paid extensions, with flb install or by hand' },
    read: { label: 'Read', description: 'Read your organizations and their stats, and private listings you have access to' },
    'instance:register': { label: 'Register instances', description: 'Mint codes to connect a Fleetbase instance' },
};

export function releaseStatus(status) {
    return RELEASE_STATUSES[status] ?? { tone: 'idle', icon: 'minus', label: status ?? 'Unknown' };
}

export function listingStatus(status) {
    return LISTING_STATUSES[status] ?? { tone: 'idle', icon: 'minus', label: status ?? 'Unknown' };
}

/** The release that matters most for a listing: the newest still in the pipeline. */
export function openRelease(releases = []) {
    return [...releases].sort((a, b) => new Date(b.created_at) - new Date(a.created_at)).find((release) => OPEN_RELEASE_STATUSES.includes(release.status)) ?? null;
}

export function liveRelease(releases = []) {
    return [...releases].filter((release) => release.status === 'published').sort((a, b) => new Date(b.published_at) - new Date(a.published_at))[0] ?? null;
}

/** A publisher organization's Stripe Connect payout status (`account.updated`). */
export const PAYOUT_STATUSES = {
    enabled: { tone: 'ok', icon: 'check', label: 'Payouts on', hint: 'Sales are paid out on your schedule.' },
    pending: { tone: 'you', icon: 'arrowRight', label: 'Finish setup', hint: 'Stripe needs your business and bank details.' },
    restricted: { tone: 'you', icon: 'alert', label: 'Action needed', hint: 'Stripe needs more information before it pays out.' },
    rejected: { tone: 'fail', icon: 'x', label: 'Rejected', hint: 'Stripe closed this account. Contact Fleetbase.' },
};

/** A purchase's status. */
export const PURCHASE_STATUSES = {
    paid: { tone: 'ok', icon: 'check', label: 'Paid' },
    refunded: { tone: 'idle', icon: 'minus', label: 'Refunded' },
    disputed: { tone: 'fail', icon: 'alert', label: 'Disputed' },
};

export function payoutStatus(status) {
    return PAYOUT_STATUSES[status] ?? { tone: 'idle', icon: 'minus', label: 'Not set up', hint: 'Connect a Stripe account to sell extensions.' };
}

export function purchaseStatus(status) {
    return PURCHASE_STATUSES[status] ?? { tone: 'idle', icon: 'minus', label: status };
}

/** A registered instance's status (staff admin console). */
export const INSTANCE_STATUSES = {
    active: { tone: 'ok', icon: 'check', label: 'Active' },
    revoked: { tone: 'idle', icon: 'ban', label: 'Revoked' },
};

/** One install of an extension on an instance, as the instance reported it. */
export const INSTALL_STATUSES = {
    installed: { tone: 'ok', icon: 'check', label: 'Installed' },
    installing: { tone: 'wait', icon: 'spinner', label: 'Installing' },
    failed: { tone: 'fail', icon: 'x', label: 'Failed' },
    uninstalled: { tone: 'idle', icon: 'minus', label: 'Uninstalled' },
};

export function instanceStatus(status) {
    return INSTANCE_STATUSES[status] ?? { tone: 'idle', icon: 'minus', label: status ?? 'Unknown' };
}

export function installStatus(status) {
    return INSTALL_STATUSES[status] ?? { tone: 'idle', icon: 'minus', label: status ?? 'Unknown' };
}

/** A licence's status, and how it was got (staff admin console). */
export const LICENCE_STATUSES = {
    active: { tone: 'ok', icon: 'check', label: 'Active' },
    revoked: { tone: 'idle', icon: 'ban', label: 'Revoked' },
    expired: { tone: 'idle', icon: 'clock', label: 'Expired' },
};

export const LICENCE_KINDS = { free: 'Free', paid: 'Paid', grant: 'Access grant' };

export function licenceStatus(status) {
    return LICENCE_STATUSES[status] ?? { tone: 'idle', icon: 'minus', label: status ?? 'Unknown' };
}

/** An account's status (staff admin console). */
export const ACCOUNT_STATUSES = {
    active: { tone: 'ok', icon: 'check', label: 'Active' },
    pending_verification: { tone: 'you', icon: 'clock', label: 'Email not verified' },
    suspended: { tone: 'fail', icon: 'ban', label: 'Suspended' },
    removed: { tone: 'idle', icon: 'minus', label: 'Removed' },
};

export function accountStatus(status) {
    return ACCOUNT_STATUSES[status] ?? { tone: 'idle', icon: 'minus', label: status ?? 'Unknown' };
}

const ENDED_SUBSCRIPTION_STATUSES = ['canceled', 'unpaid', 'incomplete_expired'];

export function subscriptionEnded(subscription) {
    return ENDED_SUBSCRIPTION_STATUSES.includes(subscription?.status);
}

/** A subscription's state as its buyer reads it: Stripe's status, and whether it is set to end. */
export function subscriptionStatus(subscription) {
    if (subscriptionEnded(subscription)) {
        return { tone: 'idle', icon: 'minus', label: 'Ended' };
    }
    if (subscription.cancel_at_period_end) {
        return { tone: 'you', icon: 'alert', label: 'Ending' };
    }
    if (subscription.status === 'past_due') {
        return { tone: 'fail', icon: 'alert', label: 'Payment failed' };
    }
    if (subscription.status === 'trialing') {
        return { tone: 'ok', icon: 'check', label: 'Free trial' };
    }
    return subscription.status === 'active' ? { tone: 'ok', icon: 'check', label: 'Active' } : { tone: 'idle', icon: 'minus', label: subscription.status };
}
