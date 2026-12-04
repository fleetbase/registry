> v2.0.1 ~ "Private listings stay out of discovery, a secrets scan fix, and a release deploys itself"

---
## Highlights

- **Private listings are not for discovery.** A private listing no longer shows in the catalog list, search, publisher pages or category counts, for anyone: not for its owner, and not for an organization it was granted to. Those with access open it by its slug or id, and it shows in what they have installed. `GET /v1/catalog/extensions?private=1` adds the private listings the caller may see, for an instance resolving what it has installed. ([#32](https://github.com/fleetbase/registry/pull/32))
- **The cloud instance sees private listings as the company it acts for.** A request from the Fleetbase Cloud instance that names a company (`X-Registry-Tenant`) is answered for that company's organization, on catalog routes and in the access checks of instance routes. A subscriber no longer reaches a private listing of the platform's own organization, by link or on install. ([#32](https://github.com/fleetbase/registry/pull/32))
- **The secrets scan no longer takes a placeholder for a private key.** A console bundle that carries a form placeholder such as `-----BEGIN PRIVATE KEY-----` failed the scan, which blocked releases with ready-built console files. The rule now needs a block from the header to its `END` footer with key material in it. Real keys are still found: PEM, OpenSSH, PGP, encrypted PEM, and keys escaped inside JSON or code. ([#31](https://github.com/fleetbase/registry/pull/31))
- **Merging a release branch deploys it.** After the tag is pushed, `release.yml` moves `deploy/qa` to the release commit, waits for that deploy to succeed, then does the same for `deploy/production`. A release whose version or notes are refused deploys nothing. Pushing to `deploy/<stack>` by hand works as before.

---
## Works with

- Fleetbase `v0.9.0` and later. registry-bridge `0.4.1` asks for private listings where it needs them; older bridges keep working, and show a private extension an instance installed by its short reference.
- `@fleetbase/cli` `2.0.x`

---
## Deploying

Nothing to run by hand: merging this release deploys it to qa and then to production. There are no migrations.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
