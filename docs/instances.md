# Instance API

An instance registers itself the first time it can: no code and no sign-up (see
[Self-registration](#self-registration)). It gets an instance token at once and an organization of
its own, and is *unlinked* until its administrator confirms from an emailed link.

The manual path stays: an organization owner or admin mints a registration code, pastes it into
the instance (console admin page or `flb instance register`), and the instance exchanges it for an
instance token. Use it for an install that cannot reach the registry on its own schedule
(air-gapped), one that turned self-registration off, and to put an instance in a particular
organization.

Instance tokens are `flbi_` + 40 random characters, shown once and stored as SHA-256 in
`instances.token_hash`. They go through the same `TokenGuard` as personal tokens with a kind
check: the `auth:instance` guard accepts only `flbi_` tokens and `auth:token` only `flbp_`
tokens, so neither works on the other's routes. Setting `instances.status` to `revoked`
disables a token.

| Method and path | Purpose |
| --- | --- |
| `POST /v1/instances/register` | No bearer token. Body: `code`, `name`, `kind` (`self_hosted`; `cloud` is 422, since only the signed `register/cloud` makes a cloud instance), optional `host`, `console_version`, `api_version`, `previous_token`. Redeems the code (single use, 15 minutes) and returns `{token, token_type, rotated, instance}`; the token is never shown again. 201 for a new instance, 200 when an existing one was rotated (see [Re-registration](#re-registration)) |
| `POST /v1/instances/register/auto` | No bearer token and no code: an instance registers itself. Body: `name`, `host` and `instance_key` (required), optional `console_version`, `api_version`, `previous_token`, `organization_name`, `owner: {email, name}`. Same response as `register`; `instance.linked` is false. See [Self-registration](#self-registration) |
| `PUT /v1/instances/me/owner` | An unlinked instance names its owner, or names it again to have the link re-sent. Body: `email`, optional `name` and `organization_name` (renames the instance's organization while it has no member). 202 `{owner: {status}}`; 409 `instance_linked` once it has an owner; 429 `too_many_owner_requests` |
| `GET /v1/instances/me` | The instance, its organization, and the organization's licences with `seats_used` and `activated_here`. `instance.linked` and `instance.owner_status` (`confirmed`, `pending`, `none`) say whether its owner has confirmed |
| `PATCH /v1/instances/me` | The versions the instance runs now, after an upgrade, without registering again (the token stays). Body: `console_version` and/or `api_version` (at least one, 64 characters at most). 200 `{instance}`. See [Versions after an upgrade](#versions-after-an-upgrade) |
| `GET /v1/instances/me/updates?channel=` | Every extension installed on the instance: the installed release, the newest compatible published release, `update_available`, and `latest_patch` / `latest_minor`: the newest compatible release newer than the installed one within a patch (`~x.y.z`) or minor (`^x.y.z`, so 0.x stays on its minor) update policy, or null. `channel=beta` includes beta releases |
| `GET /v1/instances/me/compatibility?console=&api=&channel=&host[<package>]=&policy=` | Pre-upgrade check (see [Pre-upgrade compatibility](#pre-upgrade-compatibility)): for a target console and/or API version, every installed extension with `installed_compatible`, the newest compatible published release (`compatible`), `compatible_release_exists` and an `action` (`keep`, `update`, `downgrade`, `blocked`). `meta.compatible` is false while any extension is `blocked`; `meta.blocking_extensions` lists their slugs. Staff read any instance at `GET /v1/admin/instances/{inst_id}/compatibility` with the same query, and list every instance at `GET /v1/admin/instances` (see the [admin console](api.md#admin-console)) |
| `GET /v1/instances/me/releases/{release}/dist` | The release's prebuilt engine dist (`rel_` id), as `dist.url` names it. Free extensions: any active instance. Paid: 403 unless the instance's organization owns the extension or holds an active licence, checked on every request. `X-Checksum-Sha256`, ETag, 304; yanked releases stay downloadable; 404 when the release has no dist or the listing is suspended |
| `POST /v1/instances/me/installs` | Body: `extension` (slug, `ext_` id or an npm/Composer package name), `version` or `release` (`rel_` id), `status` (`installing`, `installed`, `failed`), optional `error`, `installed_by`. Returns `{install, activation}` |
| `DELETE /v1/instances/me/installs/{extension}` | Reports an uninstall (scoped npm names work in the path). Returns `{install, deactivated}` |
| `POST /v1/instances/register/cloud` | Fleetbase Cloud only. No bearer token and no code: signed with the platform secret (see [Fleetbase Cloud](#fleetbase-cloud)). Body: `host` (required), optional `name`, `console_version`, `api_version`, `previous_token`. Same response as `register` |
| `GET /v1/instances/me/tenant-installs?page=&per_page=` | Cloud instance only: every installed extension per cloud company (`company_uuid`, `extension`, `packages`, `release`), 500 a page |

## Self-registration

`POST /v1/instances/register/auto` lets a self-hosted install register with nothing typed by
anyone. registry-bridge calls it when the first administrator is created, on every deploy, from
the scheduler and when an administrator opens the Extensions page.

registry-bridge 0.5.1 and later leave out onboarding, deploys and the scheduler when the install
is a developer's machine or a CI run: an `APP_URL` on a placeholder host (see below) or
`APP_ENV=testing`. Those register only when someone asks (an administrator opens Extensions, an
install, `php artisan registry:auto-register`).

**What it creates.** An instance (kind `self_hosted`) with its token, and an organization for it,
with no members. No account is created.

- The instance is named `name`, unless that is the app name every install starts with
  (`Fleetbase`, also `Laravel`): then it is named after its host name (`fleet.acme.com`).
- The organization is named `organization_name` (the first administrator's company, sent with
  `owner`), else the instance's name. Its slug is the name's, cut to 40 characters, with eight
  random characters after it (`fleet-acme-com-x7k2m9qp`): anyone can send any name, so it must not
  take a slug a publisher would want.
- An instance registered before v2.3.0 was named `Fleetbase` like every other, and so was its
  organization. While nobody has claimed the organization, both are renamed after the host the
  next time the instance registers or reports its versions (`organization.renamed`, `reason:
  generic_name`). A claimed organization keeps its name.

**Placeholder hosts.** A host that is nobody's address: none, `localhost`, a loopback or other
reserved IP address (`127.0.0.1`, `::1`, `0.0.0.0`), a name without a dot (a container name), or a
name under `localhost`, `example.com`, `example.org`, `example.net`, `.local`, `.localhost`,
`.test`, `.example`, `.invalid`, `.internal` or `.lan`. A private network address (`10.x`,
`192.168.x`) is someone's install and is not one. The registry accepts such a registration (a
developer needs it to install anything) and marks it: `placeholder_host` in the admin console's
instances, with a filter. `php artisan registry:placeholder-instances` lists the ones CI runs and
local installs left behind (see [Cleaning up](#cleaning-up-placeholder-instances)).

**Unlinked.** The instance is unlinked (`instance.linked` false, `instances.linked_at` null) until
someone confirms they own it. Unlinked, it can do everything a free public extension needs:
catalog, install reports (the free licence is created for its organization), updates,
compatibility and dist downloads. It cannot:

- buy: `POST me/purchases/checkout` is 403 `instance_unlinked`;
- see or install a private extension, or download a paid one, whatever its organization holds;
- be given access: a grant to an organization nobody owns yet is refused (422).

Its organization has no page under `/v1/catalog/publishers`, since anyone could have sent its
name. Instances registered with a code or by the cloud platform are linked from the start.

**The owner.** An instance does not prove that it reads a mailbox, so the address it sends as
`owner.email` (the first administrator of the install) gets nothing by being named:

- a single-use link goes to the address (`/instances/link/{token}`, valid
  `REGISTRY_INSTANCE_CLAIM_DAYS`, 7 by default);
- the address has no account: the page behind the link asks for a name and a password and creates
  the account (email verified, the link proved it) with its personal organization;
- the address has an account: its owner signs in and confirms. The link alone is not enough, and
  another signed-in account is refused (`wrong_account`);
- either way the account becomes the owner of the instance's organization, the instance is linked
  and `registered_by` is that account. The instance keeps its token;
- "This wasn't me" ends the link, and that instance cannot write to the address again.

The response to the instance, and the email, are the same whether or not the address has an
account: an instance cannot use the registry to find out who has one. The email carries the
instance's host name and nothing else an instance wrote (not its name, not the person's name).
The address is kept only while the link can be used: it is erased when the link is confirmed,
declined, replaced or expires. A hash stays, for the limits below.

Without `owner` the instance registers with no personal data at all and stays unlinked; it can
name an owner later with `PUT me/owner`, which also re-sends the link.

**Finding the same instance again.** Registering again rotates the instance (200,
`rotated: true`, same `inst_` id, installs and seats) when it is matched by

1. `previous_token`, its current token; else
2. `instance_key` together with the same host. The key is 32 to 128 characters the install
   generates once and keeps; the registry stores its SHA-256.

The host alone never matches (anyone can claim a host), and the key on another host is a new
instance (a copy of the database on a staging host). A key and host that belong to a revoked
instance answer 403 `instance_revoked`, so a staff revoke is not undone by registering again.

**Limits.** Per IP address: `REGISTRY_INSTANCE_AUTO_REGISTER_PER_MINUTE` (5) and
`REGISTRY_INSTANCE_AUTO_REGISTER_PER_DAY` (30) registrations. Confirmation emails: one address
receives at most `REGISTRY_INSTANCE_CLAIM_EMAILS_PER_ADDRESS` (3) in 24 hours whichever instances
ask (more are accepted and not sent), one instance may ask for
`REGISTRY_INSTANCE_CLAIM_EMAILS_PER_INSTANCE` (5) in 24 hours (then 429), and asking for the same
address again within 10 minutes sends nothing. `REGISTRY_INSTANCE_AUTO_REGISTER=false` turns the
endpoint off (403 `auto_register_disabled`).

**Moving a linked or unlinked instance to another organization.** Mint a code in that organization
and register with it: the instance sends its token as `previous_token`, so its installs move (see
[Re-registration](#re-registration)).

| Method and path | Purpose |
| --- | --- |
| `GET /v1/instance-claims/{token}` | What the link is for: `{state: open, instance: {name, host}, email, name, has_account, signed_in, signed_in_as_owner, expires_at}`, or `{state: unavailable}` (used, expired, replaced, or the instance is revoked or already has an owner). Always 200 |
| `POST /v1/instance-claims/{token}/account` | `name`, `password` (the sign-up rule). Creates the account for the link's address, makes it the owner, links the instance and signs in on the website. 201; 409 `account_exists` when the address has an account; 410 `link_unavailable` |
| `POST /v1/instance-claims/{token}/confirm` | Website session of the account that has the link's address. 200; 401 without a session (a personal token is not one); 403 `wrong_account`; 410 `link_unavailable` |
| `POST /v1/instance-claims/{token}/decline` | "This wasn't me". 200 whatever the link's state |

Events: `instance.registered` and `instance.reregistered` carry `auto: true` (and `matched_by`:
`token` or `key`); `instance.owner_requested` (`sent`, and `reason` when no email went out),
`instance.linked` and `instance.owner_declined`. None carries an address.

### Versions after an upgrade

The registry answers updates and compatibility from the instance's `console_version` and
`api_version`. An instance that keeps its token never registers again, so registration alone
would leave them at the versions it had then. `PATCH /v1/instances/me` updates them: registry-bridge
0.5.1 and later send it on boot and from the scheduler (self-hosted every 30 minutes, Fleetbase
Cloud every 5) when the versions it detects differ from the ones the registry last returned, which
is once after an upgrade. A version left out of the body is kept. `instance.versions_reported`
records `from` and `to` when one changed. An older bridge never sends it and keeps working; an
older registry answers 405, which the bridge remembers for a day.

### Cleaning up placeholder instances

`php artisan registry:placeholder-instances [--days=7] [--json]` lists the instances that are
self-hosted, registered themselves (no code, no confirmed owner), are on a placeholder host, have
nothing installed and no licence seat, and have not called for `--days` days. It changes nothing.
With `--remove` (and optionally `--limit=N`) it soft-deletes them, and each organization created
for one when nobody joined it and no other instance is in it, recording `instance.removed`. A
removed instance's token stops working; if it was a developer's machine after all, its bridge
registers a new instance the next time it is asked to. Revoking would refuse that for good
(`instance_revoked`), which is why the command removes and does not revoke.

## Fleetbase Cloud

The cloud console's API registers one instance per deployment (kind `cloud`,
`meta.platform`) in the organization `REGISTRY_CLOUD_ORGANIZATION`, on boot and without a code:
`X-Registry-Timestamp` (unix seconds, within 5 minutes), `X-Registry-Nonce` (16 to 64 characters,
single use) and `X-Registry-Signature: v1=<hex HMAC-SHA256 of "{timestamp}.{nonce}.{body}" with
REGISTRY_CLOUD_PLATFORM_SECRET>`. A missing secret answers 403, a bad, expired or replayed
signature 401. Re-registration rotates the same instance by `previous_token`, else by host,
else it adopts the tokenless instance `registry:import` prepared. That instance serves every cloud
company: `X-Registry-Tenant: <company uuid>` on any instance route makes it act for that company's
organization (licences in `me`, install rows and seats, checkouts and hand-offs); an unknown company
gets an organization named from `X-Registry-Tenant-Name`. Other instances never act for anyone. The
package gate lets the cloud instance download a paid package while one of its companies holds an
active seat on it.

## Pre-upgrade compatibility

How `GET /v1/instances/me/compatibility` decides:

- The target is the core an upgrade moves to: `console` is the console's `package.json`
  version and `api` the installed `fleetbase/core-api` version, as an instance reports them at
  registration. At least one is required; both must be versions (`v0.8.1` and `0.8` are fine,
  `latest` or `dev-main` are 422), because an unparseable version matches every range.
- Ranges are the release's `compat` (from `extension.json`), evaluated exactly like
  `me/updates`. A side that is not given does not constrain. Only `published` releases are
  offered; `channel=beta` adds beta releases. The installed release may be yanked and still
  count as `keep` when its ranges accept the target.
- `host[@fleetbase/ember-ui]=…&host[@fleetbase/ember-core]=…` (the versions the target
  console ships) adds `dist: {built_against, compatible, reasons}` for the release the action
  points at, compared like the installer's host-modules check (`policy=minor` by default, or
  `exact`, `major`). A dist that does not fit never blocks: the installer rebuilds the engine.
- Private extensions (once `extensions.visibility` exists) are described only to their own
  organization's instances and to organizations with an active licence; other instances get
  `{id, slug, name: null}` with `action: blocked`, `reason: no_access` and no release data.
  Staff see everything.

## Re-registration

- Registering an instance that is already registered rotates it instead of creating a second
  one: the same `instances` row (same `inst_` id) gets the new name, host and versions and a
  new token, the old token stops working, and its installs and licence seats stay where they
  are. The response is 200 with `rotated: true`.
- The instance is matched by `previous_token` (its current token, which the console and
  `flb instance register` send) when it belongs to an active instance of the code's
  organization; else by `host`, when an active instance of that organization has the same host
  (scheme, case and a trailing slash ignored; the most recently seen one when there are
  several). A console that lost its token is therefore still rotated from the same host.
- A new host, an empty host, or a host registered only in another organization creates a new
  instance (201).
- A `previous_token` of an instance in another organization moves the console: a new instance
  is created in the code's organization, the old one is revoked with its seats released, and
  its open installs move to the new instance, which claims seats in its own organization on its
  next install report.
- The `instance.registered` or `instance.reregistered` event records `matched_by` (`token` or
  `host`) and, for a move, the `replaced` instance.

## Install rules

- One `installs` row per attempt: `installing` opens it, `installed` or `failed` closes it.
  When a release is installed, earlier `installed` rows for that extension become
  `uninstalled`, so each instance counts once in the catalog's install counts.
- Each row records its lifecycle for analytics: `installed_at` when it succeeds, then
  `replaced_at` when a newer install on the instance takes over (that row gets
  `previous_release_uuid`: an update) or `uninstalled_at` when the instance removes it.
- `installing` and `installed` claim a licence seat (seat = instance) and return the
  activation. Free extensions get an automatic `free` licence for the instance's organization
  on first install, with unlimited seats (`max_activations` null). Paid extensions need an
  active licence with a free seat, else 403. A revoked or expired licence counts as none.
- A new install (`installing`) needs a published listing, a published release and a hosting
  value that matches the instance kind (422 otherwise). `installed` and `failed` also accept
  a yanked release, since an instance may already have it.
- `failed` releases the seat, unless an earlier release of the extension is still installed
  (a failed upgrade).
- Compatibility comes from `releases.compat` (`{"console": "<range>", "api": "<range>"}`,
  npm/Composer range syntax, evaluated with composer/semver). A side with no range accepts any
  version; an instance that does not report a version, or reports one that is not semver,
  is not constrained on that side; a range that does not parse never matches.
