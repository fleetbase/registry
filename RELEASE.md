> v2.3.0 ~ "Subscriptions, Sign in with Fleetbase, and instances that report their versions"

---
## Highlights

- **Subscriptions, behind a switch.** With `REGISTRY_SUBSCRIPTIONS=true`, a publisher can price a listing monthly, yearly or both, with a free trial of up to 30 days, and buyers subscribe on the website or from an instance. Renewals keep the licence going; a cancelled or unpaid subscription ends it after the paid period and 3 days of grace. Buyers cancel, resume and change their card from their billing page (Stripe customer portal); staff see and cancel subscriptions in the admin console, and finance and payouts show recurring figures. Off by default: nothing changes until the switch is on.
- **Sign in with Fleetbase.** "Continue with Fleetbase" on the sign-in and sign-up pages, and connecting a Fleetbase account from the profile, once `FLEETBASE_OAUTH_ISSUER`, `FLEETBASE_OAUTH_CLIENT_ID` and `FLEETBASE_OAUTH_CLIENT_SECRET` name an OAuth app on a Fleetbase API.
- **An instance reports its versions after an upgrade.** `PATCH /v1/instances/me` takes `console_version` and `api_version` from an instance's own token. Until now the registry kept the versions an instance had when it registered, so an upgraded instance (Fleetbase Cloud included) was offered updates and compatibility answers for its old versions. registry-bridge 0.5.1 sends them on boot and from the scheduler when they change; the token stays the same. `instance.versions_reported` records the change.
- **Instances are named after their host, not "Fleetbase".** An instance that registers itself with the default app name is named after its host (`fleet.acme.com`), and so is the organization made for it (slug `fleet-acme-com-…`). Existing unclaimed organizations still called "Fleetbase" are renamed the next time their instance registers or reports its versions. A claimed organization keeps its name.
- **Placeholder hosts are marked.** Instances on `localhost`, a loopback address, a `.test`, `.local` or similar name are CI runs and developers' machines. They can still register (a developer needs that to install anything), and the admin console marks them and can filter them in or out.
- **The admin console tells instances and organizations apart.** The instances list shows each organization's slug and has an Owner column (Linked, or Unlinked with or without a pending owner). Organizations created by a self-registering instance are marked Self-registered, or Unclaimed while nobody has joined, with a filter.
- **A command for the instances CI runs left behind.** `php artisan registry:placeholder-instances` lists self-registered, unclaimed instances on a placeholder host with nothing installed and not seen for `--days` (7). It changes nothing unless given `--remove`, which soft-deletes them and the organizations made for them.

---
## Security

- **A personal token can no longer create a wider token** ([GHSA-6pq5-3xcc-qr8v](https://github.com/fleetbase/registry/security/advisories/GHSA-6pq5-3xcc-qr8v), high).
  - A token created with another token gets only scopes the creating token holds (`*` only from `*`). It is pinned to the same organization when that token is pinned, and never expires later.
  - Revoking a token now revokes the tokens it created.
  - The account and organization routes now check scopes:
    - organization reads and stats need `read`;
    - changes to the account or an organization, members, Stripe Connect, payouts and billing need `*`;
    - website checkout needs `install`.
  - Any personal token still reads its own account and lists its tokens. The website session holds `*`.
- **Listing overviews are stored sanitised.** `promotional_text` is reduced to the website's allow-list when it is saved, and a migration cleans what is already stored, so every client gets safe HTML.

---
## Fixed

- **An expired grant no longer blocks a new one.** An organization whose access grant had expired could not be granted access again ("already has access"). Only unexpired grants count now.
- **"Reviewed by Fleetbase" means a person approved the latest release.** The mark on an extension page shows only when someone at Fleetbase approved its latest published release, and the publisher page counts those releases. Before, any published release counted. Imported releases count as reviewed. Releases in the catalog API carry `reviewed`.
- **Tags filter the catalog.** A tag on an extension page opens Discover filtered by that tag (`/?tag=…`) instead of running a text search.
- **Website and Studio copy says what the registry does.**
  - Search covers names, subtitles and descriptions.
  - A paid licence covers up to N instances of the buyer's organization (`REGISTRY_LICENCE_MAX_ACTIVATIONS`, 5 by default).
  - The install tabs say that an instance installs a paid extension with its own token, and show Composer in `api/extensions` for a manual install.
  - Studio says which changes send a release to review, and when the publisher gets an email.
- **Clearer API messages.**
  - Install and checkout refusals say "Fleetbase Cloud" or "self-hosted".
  - Release check and release transition messages read as sentences.
  - Messages about resending the owner link point to Admin → Registry Config.
- **The extension schema and the docs match the code.** `extension.schema.json` describes `listing.description`, `promotional_text` and `permissions` as the registry treats them, and its compatibility examples are for Fleetbase 0.9. No manifest that validated before fails now.

---
## Works with

- registry-bridge `0.5.1` and later report versions; `0.5.0` and older keep working and never send them.
- Fleetbase `v0.9.0` and later.
- **Personal tokens:**
  - A token without `read` can no longer list organizations.
  - A token without `*` can no longer change the account or an organization, or reach payouts and billing.
  - A CI token with only `publish` still publishes.
  - Tokens created before this release have no recorded parent, so revoking the token that made them doesn't revoke them.
- The text of three API errors changes: the hosting refusal on install and checkout, the 409 for a release transition, and the manifest checks. Their codes and statuses stay the same. A client that matches on the old text needs the new text.

---
## Deploying

Nothing to run by hand: merging this release deploys it to qa and then to production. Its migrations (Fleetbase sign-in on accounts, subscription plans on prices, the subscriptions table, the parent token on tokens, and a one-time clean of stored promotional text) run when the app task starts.

- **Sign in with Fleetbase:** create an OAuth app on each Fleetbase API (scopes `openid`, `profile`, `email`; redirect `https://<registry host>/auth/fleetbase/callback`) and set the three `FLEETBASE_OAUTH_*` settings before deploying.
- **Before turning subscriptions on:** a scheduler for the hourly `registry:subscriptions-sync` (the service runs none today), the subscription events on the Stripe platform webhook endpoint (see [Commerce](docs/commerce.md)), and optionally `STRIPE_PORTAL_CONFIGURATION`.

After it is live, `php artisan registry:placeholder-instances` (without `--remove`) lists the CI and local instances to review.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
