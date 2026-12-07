> v2.1.0 ~ "A staff admin console: instances, organizations, accounts, extensions and the audit log"

---
## Highlights

- **A staff admin console at `/admin`.** Next to the review console, Fleetbase staff now see every registered instance (organization, host, versions, last seen, what is installed and the licence seats held), every organization (members, instances, listings, licences held), every account, every listing whatever its status or visibility, every licence, and the audit log. Each list has search, filters and pages. ([#35](https://github.com/fleetbase/registry/pull/35))
- **Staff actions, each with a reason and an audit event.** Suspend an account or lift a suspension, revoke an account's token or session, revoke or reinstate an instance (revoking releases its licence seats), and verify an organization or remove its verification. Listings are suspended, lifted and featured, and licences revoked and reinstated, from the same console. Suspending an account and revoking an instance also need the id typed. ([#35](https://github.com/fleetbase/registry/pull/35))
- **A new `admin` token scope, and writes only from the website.** The console's data needs the `admin` scope and a staff organization; `review` does not open it. Its writes also need the website session of a staff member: a personal token is refused whatever its scopes. Each write records its audit event in the same transaction, and does not happen if the event cannot be written. ([#35](https://github.com/fleetbase/registry/pull/35))
- **Personal data is kept short.** Email addresses are masked in the accounts list and are not searched; a full address finds its account without reaching a URL. Tokens show only their prefix and last four characters. Opening an account is itself recorded. Token values, hashes, codes and payment ids are never shown. ([#35](https://github.com/fleetbase/registry/pull/35))
- **The staff licence list pages.** `GET /v1/admin/licences` answers `{data, meta}` when asked for a `page` and accepts `kind=grant`. Without `page` it answers the plain list it always did. ([#35](https://github.com/fleetbase/registry/pull/35))

---
## Works with

- Fleetbase `v0.9.0` and later. Nothing changes for instances or registry-bridge.
- `@fleetbase/cli` `2.0.x`

---
## Deploying

Nothing to run by hand: merging this release deploys it to qa and then to production. There are no migrations. Staff are the members of an organization flagged with `php artisan registry:staff`, as before; they sign in on the website and open **Admin**.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
