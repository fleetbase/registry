> v2.3.0 ~ "Instances report their versions, and CI runs are told apart"

---
## Highlights

- **An instance reports its versions after an upgrade.** `PATCH /v1/instances/me` takes `console_version` and `api_version` from an instance's own token. Until now the registry kept the versions an instance had when it registered, so an upgraded instance (Fleetbase Cloud included) was offered updates and compatibility answers for its old versions. registry-bridge 0.5.1 sends them on boot and from the scheduler when they change; the token stays the same. `instance.versions_reported` records the change.
- **Instances are named after their host, not "Fleetbase".** An instance that registers itself with the default app name is named after its host (`fleet.acme.com`), and so is the organization made for it (slug `fleet-acme-com-…`). Existing unclaimed organizations still called "Fleetbase" are renamed the next time their instance registers or reports its versions. A claimed organization keeps its name.
- **Placeholder hosts are marked.** Instances on `localhost`, a loopback address, a `.test`, `.local` or similar name are CI runs and developers' machines. They can still register (a developer needs that to install anything), and the admin console marks them and can filter them in or out.
- **The admin console tells instances and organizations apart.** The instances list shows each organization's slug and has an Owner column (Linked, or Unlinked with or without a pending owner). Organizations created by a self-registering instance are marked Self-registered, or Unclaimed while nobody has joined, with a filter.
- **A command for the instances CI runs left behind.** `php artisan registry:placeholder-instances` lists self-registered, unclaimed instances on a placeholder host with nothing installed and not seen for `--days` (7). It changes nothing unless given `--remove`, which soft-deletes them and the organizations made for them.

- **Subscriptions, behind a switch.** With `REGISTRY_SUBSCRIPTIONS=true`, a publisher can price a listing monthly, yearly or both, with a free trial of up to 30 days, and buyers subscribe on the website or from an instance. Renewals keep the licence going; a cancelled or unpaid subscription ends it after the paid period and 3 days of grace. Buyers cancel, resume and change their card from their billing page (Stripe customer portal); staff see and cancel subscriptions in the admin console, and finance and payouts show recurring figures. Off by default: nothing changes until the switch is on.
- **Sign in with Fleetbase.** "Continue with Fleetbase" on the sign-in and sign-up pages, and connecting a Fleetbase account from the profile, once `FLEETBASE_OAUTH_ISSUER`, `FLEETBASE_OAUTH_CLIENT_ID` and `FLEETBASE_OAUTH_CLIENT_SECRET` name an OAuth app on a Fleetbase API.

---
## Works with

- registry-bridge `0.5.1` and later report versions; `0.5.0` and older keep working and never send them.
- Fleetbase `v0.9.0` and later.

---
## Deploying

Nothing to run by hand: merging this release deploys it to qa and then to production. Its migrations (Fleetbase sign-in on accounts, subscription plans on prices, the subscriptions table) run when the app task starts.

- **Sign in with Fleetbase:** create an OAuth app on each Fleetbase API (scopes `openid`, `profile`, `email`; redirect `https://<registry host>/auth/fleetbase/callback`) and set the three `FLEETBASE_OAUTH_*` settings before deploying.
- **Before turning subscriptions on:** a scheduler for the hourly `registry:subscriptions-sync` (the service runs none today), the subscription events on the Stripe platform webhook endpoint (see [Commerce](docs/commerce.md)), and optionally `STRIPE_PORTAL_CONFIGURATION`.

After it is live, `php artisan registry:placeholder-instances` (without `--remove`) lists the CI and local instances to review.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
