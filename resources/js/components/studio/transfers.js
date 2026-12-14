/**
 * Helpers for transferring a listing to another organization: what an offer says, what
 * accepting does, and the ownership entries of the listing's history.
 */

/** Packages whose namespace stays with the previous owner (the listing keeps the names). */
export function guestPackages(transfer) {
    return (transfer?.packages ?? []).filter((item) => item.namespace && item.namespace_moves === false);
}

/** What the offering side is told before it offers the listing. */
export function offerConsequences(extension, organization, { keepAccess = false } = {}) {
    const from = extension.organization?.name ?? 'your organization';
    return [
        `${organization.name} has to accept before anything changes. You can cancel the offer until then.`,
        `After that, ${organization.name} owns ${extension.name} and its releases, and decides who publishes and who has access. ${from} can no longer edit or publish it.`,
        keepAccess ? `${from} keeps access to install it.` : `${from} loses access to it, unless ${organization.name} grants it again.`,
        'Its name, package names and existing installs stay as they are. Access given to other organizations stays too.',
    ];
}

/** What the receiving side is told before it accepts. */
export function acceptConsequences(transfer, { keepPublishers = false } = {}) {
    const name = transfer.extension?.name ?? 'The extension';
    const to = transfer.to?.name ?? 'Your organization';
    const from = transfer.from?.name ?? 'the previous owner';
    const lines = [`${to} becomes the owner of ${name} and its releases. This takes effect straight away.`];

    const guests = guestPackages(transfer);
    if (guests.length) {
        const namespaces = [...new Set(guests.map((item) => item.namespace))].join(', ');
        lines.push(`It keeps its package names. The ${namespaces} namespace stays with ${from}, so new package names under it are not yours to claim.`);
    }
    lines.push(transfer.keep_access ? `${from} keeps access to install it.` : `${from} loses access to it, unless you grant it again.`);
    if ((transfer.trusted_publishers ?? []).length) {
        lines.push(keepPublishers ? 'Its trusted publishers stay and publish as you from now on.' : 'Its trusted publishers are removed. You can set them up again under Access.');
    }
    lines.push('The next public release goes through a Fleetbase review.');
    return lines;
}

/** Changes of owner as timeline entries (see `Timeline`), oldest first. */
export function ownershipEntries(transfers = []) {
    return [...transfers]
        .filter((transfer) => transfer.status === 'accepted')
        .sort((a, b) => new Date(a.decided_at) - new Date(b.decided_at))
        .map((transfer) => ({
            action: 'transfer',
            icon: 'arrowRight',
            text: `Transferred from ${transfer.from?.name ?? 'its previous owner'} to ${transfer.to?.name ?? 'another organization'}`,
            created_at: transfer.decided_at,
            by: transfer.immediate ? null : transfer.decided_by,
            actor: transfer.immediate ? 'staff' : undefined,
            reason: transfer.immediate ? transfer.note : null,
        }));
}
