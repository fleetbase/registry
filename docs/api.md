# HTTP API reference

All routes on this page live under `/v1`. Errors use the Fleetbase envelope `{"errors": ["..."]}`;
validation failures add a `fields` map. Resources are returned unwrapped; paged lists return
`{"data": [...], "meta": {total, per_page, current_page, last_page, from, to, time}}`.

## Auth and account

| Method and path | Purpose |
| --- | --- |
| `POST /v1/auth/register` | name, email, password, optional username and organization_name (the personal organization's name; defaults to name). Creates the account (status `pending_verification`) and a personal organization, emails a 6-digit code |
| `POST /v1/auth/verify` | email + code. Activates the account |
| `POST /v1/auth/verify/resend` | email. Sends a new code for unverified accounts |
| `POST /v1/auth/password/forgot` | email. Always 202 with the same body; an existing, unsuspended account gets a 6-digit reset code by email (30 minutes) |
| `POST /v1/auth/password/reset` | email, code, password, password_confirmation (registration's password rule). Sets the password, revokes every token and website session of the account, marks the email verified. 422 on `code` when it is wrong, used or expired |
| `POST /v1/auth/login` | email + password (+ token_name, scopes, expires_in_days). Returns a personal token once |
| `POST /v1/auth/logout` | Revokes the token used for the request |
| `GET /v1/auth/session` | The website's session: `{authenticated, account}`. Always 200; sets the session and `XSRF-TOKEN` cookies |
| `POST /v1/auth/session` | email + password. Signs the website in with a cookie session (same errors as `login`); 400 with a Bearer header |
| `DELETE /v1/auth/session` | Signs the website out: revokes the session token and invalidates the session |
| `GET /v1/account` | The caller's account with organizations, roles and `is_staff` |
| `PATCH /v1/account` | name, username, timezone |
| `POST /v1/account/password` | current_password, password, password_confirmation. Also ends the account's other website sessions |
| `DELETE /v1/account/github` | Disconnects GitHub; returns the account. 422 when GitHub is not connected, or (`code: password_required`) when the account has no password to sign in with |
| `DELETE /v1/account/fleetbase` | Disconnects Fleetbase; returns the account (`fleetbase_connected`). 422 when Fleetbase is not connected, or (`code: password_required`) when the account has no password to sign in with |
| `GET /v1/account/tokens` | The caller's tokens, masked (`flbp_…a1b2`) |
| `POST /v1/account/tokens` | name, scopes (`read`, `publish`, `install`, `instance:register`, `review`, `admin`, `*`), expires_in_days (max 365), optional organization. Plaintext returned once. Called with a personal token, the new token is never wider than the caller (see below); 403 otherwise |
| `DELETE /v1/account/tokens/{id}` | Revoke; also revokes the tokens it created. A token without `*` may revoke only itself and the tokens it created |
| `GET /v1/organizations` | The caller's organizations with role and member count |
| `POST /v1/organizations` | name, optional slug, website, bio. The caller becomes owner |
| `GET /v1/organizations/{slug}` | Profile and members (members only) |
| `PATCH /v1/organizations/{slug}` | name, website, bio, avatar_url (owner or admin; the slug never changes) |
| `POST /v1/organizations/{slug}/members` | email + role. The email must belong to a registry account; personal organizations have one member |
| `PATCH /v1/organizations/{slug}/members/{account}` | role. Only owners grant or change the owner role |
| `DELETE /v1/organizations/{slug}/members/{account}` | Owner or admin, or a member leaving. The last owner cannot be removed or demoted |
| `POST /v1/account/instance-codes` | Optional organization (slug or id). Mints a single-use instance registration code (`XXXX-XXXX-XXXX-XXXX`) valid 15 minutes. Needs the `instance:register` scope and the owner or admin role; defaults to the token's organization, else the personal one |

**Scopes on account and organization routes.** Any personal token reads `GET /v1/account` and
lists `GET /v1/account/tokens`, whatever its scopes (`flb login` and `flb whoami` need them).
`GET /v1/organizations`, `GET /v1/organizations/{slug}` and the organization stats need `read`.
Changes to the account (profile, password, GitHub, Fleetbase) or an organization (create, update, members),
Stripe Connect, payouts and billing need `*`; website checkout (`/v1/purchases/*`) needs
`install`. The website session holds `*`. A personal token that creates a token
(`POST /v1/account/tokens`) passes on only scopes it holds (`*` only from `*`), pins the new
token to its own organization when it is pinned, never gives it a later expiry than its own, and
is recorded as its parent: revoking it revokes the tokens it created.

**Website sessions.** Every account, organization, publisher and admin route takes either a
Bearer `flbp_` token or the website's session cookie (`auth:token,web`), except the admin
console's writes (suspend an account, revoke an instance or a token, verify an organization),
which take only the website session. Signing in through
`POST /v1/auth/session` issues an `flbs_` token row that never leaves the server; the session
holds its id, it expires with `SESSION_LIFETIME` and slides forward while used, and it is
revoked on sign-out. Requests without a Bearer header that carry the session or `XSRF-TOKEN`
cookie (and `/v1/auth/session` itself) run through Laravel's session and CSRF middleware, so
POST, PUT, PATCH and DELETE need `X-XSRF-TOKEN` (419 otherwise). Bearer clients, the catalog and
the instance API never get cookies. Set `SESSION_SECURE_COOKIE=true` behind HTTPS.

**Codes.** Verification and password-reset codes are six digits, one live code per account and
purpose (a verification code never resets a password), valid 30 minutes and dead after five
wrong guesses; the `auth` rate limit (10 a minute per IP, 5 per email and IP) covers every
route that takes one.

**Sign in with GitHub.** Set `GITHUB_CLIENT_ID` and `GITHUB_CLIENT_SECRET` (a GitHub OAuth app
whose callback is `GITHUB_REDIRECT_URI`, by default `{APP_URL}/auth/github/callback`); the
website shows "Continue with GitHub" only then (`auth.providers.github`). `GET /auth/github`
asks for `read:user user:email`. The callback signs in the account linked to that GitHub user,
else the account whose email is the GitHub user's verified primary email (and links it), else
creates an account (personal organization, the GitHub login as username when free, email
verified, no password), then signs the website in like `POST /v1/auth/session`. Signed in
already, the callback connects GitHub to the current account instead (refused when another
account has that GitHub user). Suspended accounts, a cancelled or expired GitHub round trip and
a GitHub user without a verified email go back to `/sign-in` with a message.

**Sign in with Fleetbase.** The registry is an OpenID Connect client of one Fleetbase API. Set
`FLEETBASE_OAUTH_ISSUER` (that API's base URL, for example `https://api.fleetbase.io`, with no
path), `FLEETBASE_OAUTH_CLIENT_ID` and `FLEETBASE_OAUTH_CLIENT_SECRET`; the website shows
"Continue with Fleetbase" only then (`auth.providers.fleetbase`). Create the OAuth app on that
Fleetbase, with the registry's callback as its only redirect URI and the identity scopes only:

```bash
php artisan oauth-server:client create \
  --name="Fleetbase Extensions" \
  --redirect=https://registry.example.com/auth/fleetbase/callback \
  --scope=openid --scope=profile --scope=email \
  --official
```

or in the Fleetbase console under Admin, Auth Config, OAuth Apps. The callback is
`FLEETBASE_OAUTH_REDIRECT_URI`, by default `{APP_URL}/auth/fleetbase/callback`, and must equal
the app's redirect URI exactly. Fleetbase must sign with a stable key (`OAUTH_SERVER_PRIVATE_KEY`
and `OAUTH_SERVER_PUBLIC_KEY` in its environment) so every API container publishes the same one.

`GET /auth/fleetbase` reads `{issuer}/.well-known/openid-configuration` (cached for an hour; it
must name the issuer and keep its endpoints under it) and sends the browser to Fleetbase with
`openid profile email`, PKCE (S256), `state` and a `nonce`. The callback checks `state` and the
`iss` Fleetbase returns, exchanges the code, and verifies the ID token: RS256 against the
issuer's keys (refetched once for an unknown key id), `iss`, `aud`, expiry and the nonce. No
Fleetbase token is stored and none is revoked, so the Fleetbase grant stays and later sign-ins
skip Fleetbase's consent screen.

The ID token's `sub` (the Fleetbase user's public id) is the link, kept in
`accounts.fleetbase_sub`, one account per Fleetbase user. The callback signs in the account with
that `sub`, else the account whose email is the Fleetbase user's verified email (and links it),
else creates an account (personal organization, a username from the email, email verified, no
password), then signs the website in like `POST /v1/auth/session`. Accounts imported from
Fleetbase users already carry their `sub`, so they sign in without their old password as long as
the issuer is the Fleetbase they were imported from. `FLEETBASE_OAUTH_LINK_BY_EMAIL=false` turns
the email match off: an existing account then signs in with its password and connects Fleetbase
from its profile. Signed in already, the callback connects Fleetbase to the current account
instead (refused when another account has that Fleetbase user). Suspended and deleted accounts,
a cancelled or expired round trip, a sign-in that cannot be verified and a Fleetbase user
without a verified email go back to `/sign-in` with a message. Both routes share the `sso` rate
limit (20 a minute per IP).

Tokens are `flbp_` + 40 random characters, stored as SHA-256, expiring, scoped and revocable.
Send them as `Authorization: Bearer flbp_…`. Passwords are bcrypt hashes checked with
`Hash::check`, the same as core-api's `Auth::checkPassword`, so cloud users import without
a reset. Keep `BCRYPT_ROUNDS` at or above the cost of imported hashes (cloud uses 10; the
default here is 12) because Laravel's `hashed` cast refuses hashes above the configured cost.

## Public catalog

No auth. Responses are cached for 60 seconds.

| Method and path | Returns |
| --- | --- |
| `GET /v1/catalog/extensions?q=&category=&pricing=&hosting=&featured=&console=&compatible=&private=&sort=&page=&limit=` | Paged public listings (`private=1` adds the private listings the caller may see, see [private extensions](private-extensions.md)) with publisher, category, latest release, install count, compat (`console`, `api`, and `extensions`: other extensions the release needs, package name => range), price, package names, `featured_at` / `is_featured`. `featured=1` keeps staff-featured listings; `sort` is `featured` (featured first, most recently featured on top), `popular` (default), `newest`, `updated`, `name` or `price`. `console=<version>` adds `compatibility: {console, compatible, newest_compatible}` to each item (does the latest release work, and the newest published release that does); with `compatible=1` only listings that have such a release |
| `GET /v1/catalog/extensions/{slug}` | Full listing, screenshots, publisher, versions summary, and `requires_extensions: [{package, range, name, slug}]` from the latest release's `compat.extensions` (`name` and `slug` when the catalog lists that package, else null) |
| `GET /v1/catalog/extensions/{slug}/releases?channel=` | Published (and yanked) releases: versions, channels, dates, sizes, notes, compat, and `reviewed` (a person at Fleetbase approved the release; false when the review policy published it on its own; true for releases imported from the old registry) |
| `GET /v1/catalog/publishers/{slug}` | Publisher profile and their published public extensions |
| `GET /v1/catalog/categories` | Categories with published public extension counts |

Catalog releases (`latest_release`, each `versions` entry, `/releases`) and the instance
`updates` releases carry `dist`: `null`, or `{url, size, sha256, integrity, built_against}`
for a release with a prebuilt engine dist, where `built_against` holds the
`@fleetbase/ember-ui` and `@fleetbase/ember-core` versions it was built with. `url` is
`GET /v1/instances/me/releases/{release}/dist`, which an instance fetches with its token;
the same archive is also served at `GET /npm/{engine}/-/dist/{version}`.

Filters: `pricing=free|paid`, `hosting=cloud|self_hosted|both` (listings marked `both`
match either side), `category=<slug or id>[,…]`, `publisher=<slug>`, `tag=<tag>`.
Sorts: `popular` (default, by installs), `newest`, `updated`, `name`, `price`.
Slugs and public ids (`ext_…`, `org_…`) are both accepted where a slug is expected.

## Publisher API

Personal token with the `publish` scope, or the website session.

The caller needs the owner, admin or publisher role in the listing's organization; a token
pinned to an organization reaches only that organization. Other publishers' listings and
releases answer 404.

| Method and path | Purpose |
| --- | --- |
| `GET /v1/publisher/extensions` | The caller's listings, with package names, price, `readiness` and release summaries (`submitted_at`, `decided_at`: last approved or rejected) |
| `POST /v1/publisher/extensions` | name, `packages: {npm, composer}` (one or both), optional slug, organization and listing fields. Creates a draft listing with a free price (201). Idempotent on package names: names that already belong to one of the caller's listings return it (200) and add any package kind it lacks; a different name for a kind it has, names spread over two listings, or names of another publisher answer 409 |
| `GET /v1/publisher/packages/availability` | Query `organization` (slug; default as for create), `npm` and/or `composer`. For each name given, `{name, available, reason}` under `npm`/`composer`, by the rules create applies (format, reserved `@fleetbase`/`fleetbase`, the organization's namespaces, names already registered; a name one of the caller's listings holds is not available for a new one) |
| `GET /v1/publisher/extensions/{slug}` | Listing with its releases |
| `PATCH /v1/publisher/extensions/{slug}` | Listing fields (name, subtitle, description, promotional_text, category, tags, languages, highlights, setup_steps, hosting, website/repo/support/privacy/tos URLs, copyright, fa_icon). No review. `visibility` (`public`, `private`; owners and admins) switches the listing (see [Private extensions](private-extensions.md)). A field extension.json sets (`manifest_fields`) answers 422 *Set in extension.json; change it there and publish* unless the value is unchanged |
| `PUT /v1/publisher/extensions/{slug}/listing-manifest` | extension.json's `listing` block, as `flb publish` sends it: the same listing fields (category as a slug), never name, price, visibility or media. The fields present are saved and become the listing's `manifest_fields` (Studio shows them read-only); fields left out are handed back to Studio, so `{}` releases them all. No review. A trusted publishing token may call it |
| `POST`/`DELETE /v1/publisher/extensions/{slug}/icon` | Multipart `icon` (PNG, JPG or WebP, up to 1 MB) replaces the icon; DELETE removes it |
| `POST /v1/publisher/extensions/{slug}/screenshots` | Multipart `screenshot` (PNG, JPG or WebP, up to 5 MB), optional `caption`; at most 8 |
| `PATCH /v1/publisher/extensions/{slug}/screenshots` | `order`: every screenshot id once, cover first. `DELETE …/screenshots/{id}` removes one |
| `PUT /v1/publisher/extensions/{slug}/price` | `model` (`free`, `one_time`, `subscription`). One-time: `amount` (US cents), optional `sale_amount` (below `amount`) and `on_sale`. Subscription: `plans`, one or two of `{interval: month\|year, amount}`, and optional `trial_days` (0 to 30); no sale price, and 422 unless `REGISTRY_SUBSCRIPTIONS` is on. `currency` is optional (`USD` only, the default). Paid prices need the organization's Stripe account (see [Commerce](commerce.md)). Saving mirrors the price to Stripe first (a refused price is not saved, 502); a change of model, amount, currency or plans sends the next release to review; turning a sale on or off, changing the sale amount, or changing the trial length does not. The answer, like every `price` in the API, gives `model`, `amount`, `currency`, `on_sale`, `sale_amount`, `effective_amount`; a subscription adds `interval`, `plans` (monthly first) and `trial_days`, and its `amount` and `interval` are the first plan's |
| `GET /v1/publisher/extensions/{slug}/releases` | Every release with its checks |
| `GET /v1/publisher/extensions/{slug}/stats?from=&to=&group=` | The listing's analytics (see [Publisher analytics](analytics.md)); `stats.csv` with the same query is the series as CSV |
| `POST /v1/publisher/extensions/{slug}/releases` | Multipart: `manifest` (extension.json), `engine` (npm tarball, gzipped) and/or `api` (Composer tar or tar.gz), optional `dist` (the `<name>/` folder from ember-core's `fleetbase-build-engine-release`, tarred), optional `channel` (`stable`, `beta`; default from the manifest), `notes`, `submit` (submit as soon as the checks pass). Returns the release (201) |
| `GET /v1/publisher/releases/{id}` | Files, checks, submission state, review policy outcome, the review timeline with reasons and items |
| `PATCH /v1/publisher/releases/{id}` | `notes` (nullable, up to 20,000 characters, as on upload). Any status but `yanked` (422). No review; a published release's notes show in the catalog at once |
| `POST /v1/publisher/releases/{id}/submit` | 200 once submitted (or published, see the [review policy](releases.md#release-states-and-review)); 202 while checks are still running, then it is submitted when they pass; 422 with reasons when checks failed or the listing is not ready |
| `POST /v1/publisher/releases/{id}/withdraw` | Out of review, back to `uploaded`. Optional reason |
| `POST /v1/publisher/releases/{id}/yank` | Published → yanked: gone from metadata and the catalog's latest version; the archives stay downloadable for lockfiles. Optional reason |
| `GET /v1/publisher/extensions/{slug}/access` | Owners and admins: `{visibility, pending_visibility, grants}` (see [Private extensions](private-extensions.md)) |
| `POST /v1/publisher/extensions/{slug}/access` | `organization` (slug or id), optional `instances` (`inst_` ids of that organization; none = every instance), `max_activations` (null = unlimited), `expires_at`, `note`. 201 with the grant; 409 when the organization already has an active one; 422 for the owner itself or a foreign instance |
| `PATCH /v1/publisher/extensions/{slug}/access/{grant}` | Any of `instances`, `max_activations` (at least the seats in use), `expires_at`, `note`. Instances dropped from the list lose their seat |
| `DELETE /v1/publisher/extensions/{slug}/access/{grant}` | Revoke (optional `reason`): the next request is refused and the grant's seats are released |
| `GET /v1/publisher/access/organizations/{organization}` | Find an organization to grant to: `{id, slug, name, instances}`; `instances` only for staff and the organization's members, else null |
| `GET`/`POST /v1/publisher/extensions/{slug}/trusted-publishers`, `DELETE …/{id}` | Owners and admins: GitHub Actions workflows allowed to publish (see [Trusted publishing](trusted-publishing.md)). `repository` (`owner/repo`), `workflow` (file name), optional `environment`, `refs` (patterns such as `refs/tags/v*`). Deleting revokes the tokens it issued |
| `GET /v1/publisher/extensions/{slug}/transfers` | `{pending, blockers, can_manage, history}`: the open transfer offer (owners and admins), why the listing cannot be transferred right now, and its past changes of owner |
| `POST /v1/publisher/extensions/{slug}/transfer` | Owners and admins: offer the listing to another organization. `organization` (slug or id), optional `keep_access` (the previous owner receives a grant) and `note`. 201 with the offer; 422 with the reasons under `extension` or `organization`; 409 while another offer is open. See [Transferring an extension](#transferring-an-extension) |
| `DELETE /v1/publisher/extensions/{slug}/transfer` | Owners and admins: cancel the open offer |
| `GET /v1/publisher/transfers?status=pending\|all` | Offers to and from the organizations the caller owns or administers, each with `direction` (`incoming`, `outgoing`), `can_accept` and `can_cancel`. `GET …/transfers/{id}` is one offer |
| `POST /v1/publisher/transfers/{id}/accept` | Owners and admins of the receiving organization: the listing moves. Optional `keep_trusted_publishers` (default false: they are removed). 409 when the offer is no longer open; 422 when a rule no longer holds |
| `POST /v1/publisher/transfers/{id}/decline` | Owners and admins of the receiving organization. Optional `reason` |

### Transferring an extension

A listing, with its releases, moves to another organization in two steps: an owner or admin of
its organization offers it, and an owner or admin of the receiving organization accepts. The
receiver's owners and admins are emailed the offer; both sides are emailed when it completes. An
offer stays open for 14 days (`REGISTRY_TRANSFER_OFFER_DAYS`) and a listing has one open offer at
a time. Every rule is checked when the offer is made and again when it is accepted.

Not transferable: a suspended listing (staff only); a listing with a paid price, a sale or a
checkout in progress; a listing with a reserved package name (`@fleetbase/*`, `fleetbase/*`)
unless the receiver is a staff organization.

On acceptance:

- The owner changes. The slug, public id, package names, releases and other organizations'
  licences and grants stay, so installs keep working.
- A package namespace comes with the listing only when the new owner could claim it itself (its
  slug, a namespace staff granted, or one it already publishes under). Otherwise the previous
  owner keeps the namespace and the new owner cannot add new names under it; the offer shows this
  per package as `namespace_moves`.
- The new owner's access grant, if it had one, becomes its own licence and keeps its seats.
- The previous owner keeps no access unless the offer set `keep_access`.
- Trusted publishers are removed, or, with `keep_trusted_publishers`, kept and published as the
  accepting account. Publish tokens they issued are revoked either way.
- The listing's next public release goes to review (reason `ownership`).

Recorded as `extension.transfer_offered`, `extension.transferred`, `extension.transfer_declined`,
`extension.transfer_cancelled` and `extension.transfer_expired`.

## Admin API

Personal token with the `review` scope, held by a member of an `is_staff` organization.

| Method and path | Purpose |
| --- | --- |
| `GET /v1/admin/releases?status=&extension=&limit=` | The review queue, oldest first. Default statuses `submitted`, `in_review`, `approved`. Each release has `previous_version`: the extension's latest published (not yanked) release before it, null for a first release |
| `GET /v1/admin/releases/{id}` | A release with checks, policy reasons and timeline, `previous_version`, and `previous` (`id`, `version`, `published_at`, `compat`, `manifest`, `size_bytes` of that release, or null). The claim, approve, reject and publish responses have the same shape |
| `POST /v1/admin/releases/{id}/claim` | submitted → in_review |
| `POST /v1/admin/releases/{id}/approve` | Optional `reason`, `items`; publishes unless `publish: false` |
| `POST /v1/admin/releases/{id}/reject` | Required `reason` and `items: [{code, passed, note?}]` (at least one). From submitted, in_review or approved (request changes on an approval before it is published); otherwise 409 |
| `POST /v1/admin/releases/{id}/publish` | An approved release |
| `POST /v1/admin/extensions/{slug}/suspend` | Required `reason`. The listing leaves the catalog and the package endpoints; uploads and publishing stop. Its subscriptions are set to cancel at period end |
| `POST /v1/admin/extensions/{slug}/unsuspend` | Optional `reason`. Restores the status saved at suspension, and resumes the subscriptions the suspension set to cancel |
| `PUT /v1/admin/extensions/{slug}/featured` | `{featured: bool}`. Features a published listing in the catalog (`featured_at`) or stops featuring it; recorded as `extension.featured` / `extension.unfeatured` |
| `GET /v1/admin/releases/{id}/files/{engine,api,dist}` | Downloads an archive for review; recorded as `release.downloaded` |
| `GET /v1/admin/review-items` | The review requirements R1 to R6 (`registry.review.items`); approve and reject accept only these codes |
| `GET /v1/admin/facilitator-fees` | The fee in effect (`current_rate_bps`), the configured default, and every scheduled fee, newest first |
| `GET`/`POST /v1/admin/extensions/{slug}/access`, `PATCH`/`DELETE …/access/{grant}` | Access grants on any listing, as in the [publisher API](#publisher-api) |
| `GET /v1/admin/extensions/{slug}/transfers`, `POST`/`DELETE /v1/admin/extensions/{slug}/transfer` | Transfer any listing (suspended ones too), as in the [publisher API](#transferring-an-extension). `POST` with `immediate: true` and a `reason` moves the listing at once, without the receiving organization accepting; its trusted publishers are removed |
| `GET /v1/admin/licences?organization=&extension=&status=&kind=&page=&per_page=` | Licences, newest first, with organization, purchase and seats in use. `kind` is `free`, `paid` or `grant`. Without `page`: a plain list of the 100 newest. With `page`: `{data, meta}`, 25 a page (`per_page` up to 100) |
| `POST /v1/admin/licences/{id}/revoke` | Required `reason`. New installs and updates stop; running instances keep their seat |
| `POST /v1/admin/licences/{id}/reinstate` | Optional `reason`. For a won dispute or a mistaken revoke |
| `PATCH /v1/admin/licences/{id}` | `max_activations`: seats, at least the seats in use |
| `POST /v1/admin/facilitator-fees` | `rate_bps` (0 to 5000; 1000 = 10%), optional `effective_from` (now or later, never earlier) and `note`. Adds a row; rows are never edited |
| `GET /v1/admin/finance`, `/finance/purchases`, `/finance/monthly.csv`, `POST /v1/admin/purchases/{id}/refund` | Staff finance and refunds; see [Commerce](commerce.md#staff-finance-and-refunds) |
| `GET /v1/admin/subscriptions`, `POST /v1/admin/subscriptions/{id}/cancel` | Every subscription, and cancelling one at period end or at once; see [Commerce](commerce.md#staff-finance-and-refunds) |

### Admin console

Personal token with the `admin` scope (not `review`), held by a member of an `is_staff`
organization. Responses never carry a token, a token hash, a password or a Stripe account id.
People are `{id, name, username}`; an email address appears only where the table says so. Reads
are not recorded as events, except opening one account.

The writes (`POST`) are for the admin console itself: they need the website session of a staff
member, and a personal token is answered 403 whatever its scopes. Each writes its audit event in
the same transaction as the change, and fails if the event cannot be recorded. `reason` is 3 to
500 characters.

| Method and path | Purpose |
| --- | --- |
| `GET /v1/admin/instances?q=&kind=&status=&organization=&stale=&unlinked=&placeholder=&page=&per_page=` | Every registered instance, most recently seen first and never-seen last, 25 a page (`per_page` up to 100). `q` matches the name, the host or an `inst_` id; `kind` is `cloud` or `self_hosted`; `status` is `active` or `revoked` (a removed instance reads as revoked); `organization` is a slug or `org_` id; `stale=1` keeps instances not seen for 30 days (`meta.stale_after_days`) or never; `unlinked=1` keeps instances that registered themselves and whose owner has not confirmed; `placeholder=1` keeps instances on a placeholder host (localhost, a loopback address, `.test`, `.local`, …: developers and CI runs; see [instances](instances.md#self-registration)), `placeholder=0` leaves them out. Each has `id`, `name`, `host`, `placeholder_host`, `kind`, `is_platform` (the Fleetbase Cloud instance), `console_version`, `api_version`, `status`, `linked`, `owner_status` (`confirmed`, `pending`: a link is out, `none`; never the address), `organization`, `installs_count` (installed now), `seats_count` (licence seats held), `last_seen_at`, `created_at` |
| `GET /v1/admin/instances/{inst_id}` | One instance: the list fields plus `registered_by`, `last_seen_ip`, `installs` (the latest attempt per extension: installing, installed or failed, newest first, 100 at most; each with its extension, release version, status, the organization it is for and `error`), `activations` (seats held: licence id, kind, status and organization, extension, release version, `activated_at`) and `events` (the latest 20 about the instance: `kind`, `actor`, `created_at`; no payload, no address) |
| `GET /v1/admin/organizations?q=&type=&staff=&verified=&publisher=&unclaimed=&page=&per_page=` | Every organization, newest first, removed ones included (`removed_at`). `q` matches the name, the slug or an `org_` id; `type` is `personal` or `team`; `staff=1` keeps staff organizations; `verified` is `1` or `0`; `publisher=1` keeps organizations with a listing; `unclaimed=1` keeps organizations an instance created when it registered itself and nobody has joined. Each has `id`, `slug`, `name`, `is_personal`, `is_staff`, `is_verified`, `self_registered` (created by a self-registering instance), `unclaimed` (and nobody joined yet), `verified_at`, `payout_status`, `has_stripe_account`, `members_count`, `instances_count`, `extensions_count`, `licences_count` (active licences held), `removed_at`, `created_at` |
| `GET /v1/admin/organizations/{slug or org_id}` | One organization: the list fields plus `website`, `members` (`id`, `name`, `username`, `email`, account `status`, `role`, `joined_at`), `instances` (as in the instances list), `extensions` (its listings: `id`, `slug`, `name`, `status`, `visibility`, `latest_version`, `installs_count`) and `licences` (held: `id`, `extension`, `kind`, `status`, `seats_used`, `max_activations`, `expires_at`, `created_at`); each list 100 at most |
| `GET /v1/admin/accounts?q=&status=&staff=&page=&per_page=` | Every account, newest first. `q` matches the name, the username, the GitHub login or an `acct_` id, never the email address; `status` is `active`, `pending_verification`, `suspended` or `removed`; `staff=1` keeps staff. Each has `id`, `name`, `username`, `email` (masked: `d•••@a•••.com`), `email_verified`, `status`, `is_staff`, `organizations_count`, `last_login_at`, `created_at` |
| `POST /v1/admin/accounts/lookup` `{email}` | The `id` of the account with exactly this email address, or 404. A POST so the address stays out of URLs and logs |
| `GET /v1/admin/accounts/{acct_id}` | One account: the list fields with `email` in full, plus `email_verified_at`, `github_login`, `timezone`, `last_login_ip`, `removed_at`, `suspension` (`reason`, `by`, `at` while suspended), `organizations` (each with `role` and `joined_at`), `tokens` (personal tokens and website sessions, 100 at most: `id`, `name`, `masked`, `kind`, `scopes`, `organization`, `status`, `expires_at`, `last_used_at`, `last_used_ip`, `revoked_at`, `created_at`) and `events` (the latest 30 about or by the account: `kind`, `actor`, `created_at`). Records `admin.account_viewed` with the staff member as actor, once per staff member and account in 15 minutes |
| `GET /v1/admin/extensions?q=&status=&visibility=&organization=&featured=&page=&per_page=` | Every listing whatever its status or visibility, newest first, removed ones included. `q` matches the name, the slug or an `ext_` id; `organization` is a slug or `org_` id; `featured=1` keeps featured listings. Each has `id`, `slug`, `name`, `status`, `visibility`, `is_featured`, `is_paid`, `organization`, `latest_version`, `installs_count` (installed now), `licences_count` (active), `suspension_reason`, `published_at`, `removed_at`, `created_at`. Suspending, lifting and featuring are the review routes above |
| `GET /v1/admin/events?kind=&subject=&actor=&from=&to=&page=&per_page=` | The audit log, newest first, 50 a page. `kind` is a whole kind (`account.login`) or its first part (`account`); `subject` is the public id of an account, organization, instance, extension, release, licence, token or purchase; `actor` is an `acct_` id; `from` and `to` are dates, inclusive. Each has `id`, `kind`, `actor`, `created_at`, `subject` (`type`: the id's prefix, `id`, `label`, `slug`; null for other subjects) and `detail`: of the payload only `reason`, `via`, `scopes`, `fields`, `role`, `version`, `status`, `from`, `to`, `was`, `kind` and `source`, text cut at 300 characters. Never an IP address, an email address, a code or a payment id |
| `POST /v1/admin/organizations/{slug or org_id}/verify` `{reason?}` | Mark the organization as verified: its listings carry the verified mark in the catalog. 409 when it already is. Event `organization.verified` |
| `POST /v1/admin/organizations/{slug or org_id}/unverify` `{reason}` | Take the verified mark away. 409 when it is not verified. Event `organization.unverified` |
| `POST /v1/admin/tokens/{tok_id}/revoke` `{reason}` | Revoke an account's token or website session: it stops working at once. 409 when it is already revoked. Event `token.revoked_by_staff` about the token's account |
| `POST /v1/admin/instances/{inst_id}/revoke` `{reason, confirm}` | Revoke an instance: its token stops working and the licence seats it holds are released (`seats_released`). `confirm` is the instance's id. 409 for the Fleetbase Cloud instance, a removed instance and one already revoked. Event `instance.revoked` |
| `POST /v1/admin/instances/{inst_id}/reinstate` `{reason}` | A revoked instance works again with the token it had, and claims seats again on its next install report. 409 when it is not revoked or was removed. Event `instance.reinstated` |
| `POST /v1/admin/accounts/{acct_id}/suspend` `{reason, confirm}` | Suspend an account: it cannot sign in, its tokens are refused and its website sessions are revoked (`sessions_revoked`). `confirm` is the account's id. Its organizations, listings and instances are not changed. 409 for the caller's own account, a staff account, a removed account and one already suspended. Event `account.suspended` |
| `POST /v1/admin/accounts/{acct_id}/unsuspend` `{reason}` | Lift a suspension: the account goes back to the status it had and its personal tokens work again. 409 when it is not suspended. Event `account.unsuspended` |

## Maintenance mode

`php artisan registry:maintenance on [--message=]` (or `REGISTRY_MAINTENANCE=true`)
answers 503 `{errors: [message], maintenance: true}` with `Retry-After` on publishing (publisher
writes, review approve and publish) and on both checkouts, for the cutover window
([cutover runbook](cutover.md)). Catalog, packages, installs and Stripe webhooks keep working.
