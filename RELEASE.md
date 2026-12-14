> v2.3.0 ~ "Instances report their versions, and CI runs are told apart"

---
## Highlights

- **An instance reports its versions after an upgrade.** `PATCH /v1/instances/me` takes `console_version` and `api_version` from an instance's own token. Until now the registry kept the versions an instance had when it registered, so an upgraded instance (Fleetbase Cloud included) was offered updates and compatibility answers for its old versions. registry-bridge 0.5.1 sends them on boot and from the scheduler when they change; the token stays the same. `instance.versions_reported` records the change.
- **Instances are named after their host, not "Fleetbase".** An instance that registers itself with the default app name is named after its host (`fleet.acme.com`), and so is the organization made for it (slug `fleet-acme-com-…`). Existing unclaimed organizations still called "Fleetbase" are renamed the next time their instance registers or reports its versions. A claimed organization keeps its name.
- **Placeholder hosts are marked.** Instances on `localhost`, a loopback address, a `.test`, `.local` or similar name are CI runs and developers' machines. They can still register (a developer needs that to install anything), and the admin console marks them and can filter them in or out.
- **The admin console tells instances and organizations apart.** The instances list shows each organization's slug and has an Owner column (Linked, or Unlinked with or without a pending owner). Organizations created by a self-registering instance are marked Self-registered, or Unclaimed while nobody has joined, with a filter.
- **A command for the instances CI runs left behind.** `php artisan registry:placeholder-instances` lists self-registered, unclaimed instances on a placeholder host with nothing installed and not seen for `--days` (7). It changes nothing unless given `--remove`, which soft-deletes them and the organizations made for them.

---
## Works with

- registry-bridge `0.5.1` and later report versions; `0.5.0` and older keep working and never send them.
- Fleetbase `v0.9.0` and later.

---
## Deploying

Nothing to run by hand: merging this release deploys it to qa and then to production. No migrations. After it is live, `php artisan registry:placeholder-instances` (without `--remove`) lists the CI and local instances to review.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
