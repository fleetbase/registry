> v2.1.0 ~ "A staff admin console, and a listing can move to another organization"

---
## Highlights

- **A staff admin console at `/admin`.** Next to the review console, Fleetbase staff now see every registered instance (organization, host, versions, last seen, what is installed and the licence seats held), every organization (members, instances, listings, licences held), every account, every listing whatever its status or visibility, every licence, and the audit log. Each list has search, filters and pages. ([#35](https://github.com/fleetbase/registry/pull/35))
- **Staff actions, each with a reason and an audit event.** Suspend an account or lift a suspension, revoke an account's token or session, revoke or reinstate an instance (revoking releases its licence seats), and verify an organization or remove its verification. Listings are suspended, lifted and featured, and licences revoked and reinstated, from the same console. Suspending an account and revoking an instance also need the id typed. ([#35](https://github.com/fleetbase/registry/pull/35))
- **A new `admin` token scope, and writes only from the website.** The console's data needs the `admin` scope and a staff organization; `review` does not open it. Its writes also need the website session of a staff member: a personal token is refused whatever its scopes. Each write records its audit event in the same transaction, and does not happen if the event cannot be written. ([#35](https://github.com/fleetbase/registry/pull/35))
- **Personal data is kept short.** Email addresses are masked in the accounts list and are not searched; a full address finds its account without reaching a URL. Tokens show only their prefix and last four characters. Opening an account is itself recorded. Token values, hashes, codes and payment ids are never shown. ([#35](https://github.com/fleetbase/registry/pull/35))
- **The staff licence list pages.** `GET /v1/admin/licences` answers `{data, meta}` when asked for a `page` and accepts `kind=grant`. Without `page` it answers the plain list it always did. ([#35](https://github.com/fleetbase/registry/pull/35))
- **A listing can move to another organization.** An owner or admin offers the listing, with its releases, to another organization; an owner or admin there accepts or declines. One offer is open per listing and it expires after 14 days. The slug, ids, package names, releases and other organizations' access stay as they are, and installs keep working. The offer is on **Access** in Studio, incoming offers are on the Studio home, and changes of owner show in **History**. The receiving organization is emailed the offer, and both sides when it completes. ([#34](https://github.com/fleetbase/registry/pull/34))
- **What a transfer changes.** The receiver becomes the owner, and the previous owner keeps access only if the offer says so. Trusted publishing tokens for the listing are revoked, and its trusted publishers are removed unless the accepter keeps them. A namespace moves with the listing when the receiver could claim it itself; otherwise the listing stays under it as a guest. On a public listing the first release after a transfer goes to human review. ([#34](https://github.com/fleetbase/registry/pull/34))
- **What is refused.** A paid listing (a price, a purchase, a paid licence or an open checkout) is not transferred in this version. `@fleetbase/*` and `fleetbase/*` names move only to a staff organization. A suspended listing is transferred only by staff. ([#34](https://github.com/fleetbase/registry/pull/34))
- **Staff can offer or transfer any listing.** Through the API (`/v1/admin/extensions/{slug}/transfer`, `review` scope and a staff organization), staff offer any listing or, with a reason, transfer it without an acceptance. ([#34](https://github.com/fleetbase/registry/pull/34))

---
## Works with

- Fleetbase `v0.9.0` and later. Nothing changes for instances or registry-bridge: a transferred listing keeps its slug and package names.
- `@fleetbase/cli` `2.0.x`

---
## Deploying

Nothing to run by hand: merging this release deploys it to qa and then to production. One migration adds the `extension_transfers` table; it runs on its own when the new app task starts. `REGISTRY_TRANSFER_OFFER_DAYS` (default `14`) sets how long an offer stays open and does not need to be set. Staff are the members of an organization flagged with `php artisan registry:staff`, as before; they sign in on the website and open **Admin**.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
