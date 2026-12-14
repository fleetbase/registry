# Private extensions

A listing is `public` (the catalog) or `private` (`extensions.visibility`). A private listing
is meant for specific client organizations and is not for discovery: it never appears in the
catalog list, search, publisher pages, category counts or the website's Discover, for anyone,
its owner and granted organizations included. Those with access reach it by its slug or id
(the listing page, `GET /v1/catalog/extensions/{slug}`, the console's
`/extensions/extension/{slug}`), in Studio, and in what they have installed. For anyone without
access it is also absent from Composer `packages.json` and npm metadata, and every route
answers **404** for it (never 401 or 403), so its name does not leak. Paid or free, the gate
applies.

`GET /v1/catalog/extensions?private=1` adds the private listings the caller may see to the
list. It is how an instance resolves what it has installed or been granted; it is not what a
Discover page asks for.

**Who has access** (`App\Services\ExtensionAccess`): the owning organization, and any
organization holding an active `grant` or `paid` licence for it that covers the caller.
Automatic `free` licences never open a private listing. The caller is resolved from the
instance token (`flbi_`), a personal token with the `read` or `install` scope (downloads need
`install`), or the website session.

**Fleetbase Cloud.** The cloud instance acts for its companies. On a request that names a
company (`X-Registry-Tenant`) it sees what that company's organization may see, on catalog
routes as on instance routes, and not what its own organization owns: a subscriber does not
reach the platform organization's private listings, by link or on install. Without the header
(an image build fetching the extensions it ships) it is its own organization.

**Grants** are `licences` of kind `grant`: access at no charge, given by the owning organization's owners and
admins (Studio → Access, or the publisher API) or by staff (`/v1/admin/extensions/{slug}/access`).
An organization created by a self-registered instance whose owner has not confirmed it yet
cannot be given a grant (422) until the owner confirms.
A grant can be limited to some of the organization's instances (`licences.instance_uuids`): then
only those instance tokens see, download or install it, and the organization's personal tokens
do not. A grant can have seats (`max_activations`) and an expiry. Revoking one refuses the next
request (nothing is cached against it) and releases its seats. On a public paid listing a grant
is a complimentary licence.

**Caching.** Catalog responses that can hold a private listing (one by slug, its releases, a
list asked with `private=1`) are, for a caller with private access, cached server-side under a
key that names exactly the private listings it may see (`CatalogCache::key`), so a revoked grant
changes the key on the next request, and are sent `Cache-Control: private, no-cache`. Package
metadata and archives of private listings are always private. Every catalog and package
metadata response carries `Vary: Authorization`; a CDN in front of `/v1/catalog`, `/npm` and
`/composer` must forward `Authorization` (or bypass its cache when the header is present),
otherwise instances never see their private listings through it.

**Instances.** An instance that registered itself and whose owner has not confirmed it yet sees
public listings only, whatever its organization has been given (`Viewer::forInstance`).
A console's Discover does not show private listings. A granted organization
opens one by its link, and it then shows under Installed: the bridge sends its instance token
on catalog calls. `POST /v1/instances/me/installs` claims a
seat on the grant; `GET /v1/instances/me/updates` reports `access: false` and no `latest` for a
private listing whose grant was revoked. Checkout of a private listing is refused (404) to an
organization without access.

**Review.** Releases of a private listing run every automated check (secrets scan included)
and skip human review: submitted with passing checks, they are approved and published at once
(`review_policy.visibility: private`). Each release records the visibility it went out with
(`meta.visibility`). Switching to private is immediate. Switching to public is immediate only
when nothing was released; otherwise the listing stays private with `pending_visibility:
public` until its next release passes human review as a first release, and publishing that
release makes it public. Releases published while private are never a baseline for the review policy.
