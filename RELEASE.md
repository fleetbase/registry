> v2.0.0 ~ "Registry Service: the Fleetbase Extensions Registry rebuilt as a Laravel service"

---
## Highlights

- **A new registry.** The Fleetbase Extensions Registry is now a Laravel service with its own website. It replaces the Verdaccio registry (v1), which stays under `legacy/` and keeps deploying until the cutover.
- **Catalog API** (`/v1/catalog/*`). Search, categories, featured listings and extension pages with releases, screenshots, highlights and setup steps. Each answer carries a compatibility verdict for the instance that asks (`ready`, `needs_update`, `unavailable`), and a release can name the other extensions it needs.
- **npm and Composer endpoints** (`/npm/*`, `/composer/*`) for `@fleetbase/*` and `fleetbase/*` extensions, behind the licence gate: free extensions install with an instance token, paid and private ones need a licence or a grant.
- **Instances register with the registry.** A self-hosted instance uses a one-time code; the Fleetbase Cloud registers as the platform instance with a shared secret. Instances report installs, ask about compatibility before an upgrade, read update-policy windows and download prebuilt engines for installs that need no console rebuild.
- **Publishing.** A listing is managed from the `listing` block of `extension.json`. Releases are uploaded with the CLI or from GitHub Actions through trusted publishing (OIDC), pass automated checks, then go to staff review.
- **Private extensions.** Visible and installable only through an access grant or a paid licence.
- **Paid extensions.** Publishers onboard with Stripe Connect Express. Checkout runs on Stripe with optional Stripe Tax, each sale settles on the publisher with a facilitator fee, and refunds, disputes and payouts are handled. Prices are in USD.
- **Website.** Discover and extension pages, sign-in with a password or GitHub, organizations, a Billing page, and Studio for publishers: listings, releases, pricing, tokens and Insights.
- **Staff tools.** The review queue, finance and refunds, featured listings, and `registry:staff`.
- **Cutover tooling.** `registry:import` moves the cloud's registry data, with `--dry-run`, `--verify` and an anomaly report. `registry:maintenance on|off|status` pauses publishing and purchases while installs keep working.

---
## Works with

- Fleetbase `v0.9.0` (registry-bridge `0.3.1`)
- `@fleetbase/cli` `2.0.0`

---
## Deploying

1. Create the stack with [fleetbase/registry-infra](https://github.com/fleetbase/registry-infra) (`service.enabled: true`) and set the `service_configuration` keys it lists.
2. Push the release to `deploy/<stack>`. The workflow builds the image and deploys `app` and `queue`; `app` runs the migrations when it starts.
3. Run `php artisan registry:seed --force` once for the categories, then `php artisan registry:staff <organization>`.

The production move from the v1 registry is in [`docs/cutover.md`](https://github.com/fleetbase/registry/blob/main/docs/cutover.md).

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
