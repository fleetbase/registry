> v2.2.1 ~ "Instances register themselves"

v2.2.0 was tagged and deployed with these notes but without the code behind them: `POST /v1/instances/register/auto` answered 404, so every instance still had to register with a code. v2.2.1 ships that code. Nothing else changed since v2.2.0.

---
## Highlights

- **An instance registers itself.** A Fleetbase install no longer needs a registry account and a pasted code before it can install anything. `POST /v1/instances/register/auto` takes its name, host and versions and answers with an instance token: free public extensions install from the first minute. Each instance gets an organization of its own. Registration codes keep working, for air-gapped installs, installs that turn this off, and to put an instance in a particular organization. ([#37](https://github.com/fleetbase/registry/pull/37))
- **Its administrator gets the account from an email link.** The install names its first administrator. The registry emails that address one link. If the address has no account, the page behind the link asks for a name and a password and creates it; if it has one, its owner signs in and confirms. Either way that account becomes the owner of the instance's organization. ([#37](https://github.com/fleetbase/registry/pull/37))
- **Naming an address gives it nothing.** An instance does not prove it reads a mailbox. Until the link is used no account exists for the address and the instance is attached to nothing the address already has. The registry answers the instance the same way, and sends the same email, whether or not the address has an account. "This wasn't me" ends the link and stops that instance writing again. ([#37](https://github.com/fleetbase/registry/pull/37))
- **An unconfirmed instance is limited to free public extensions.** It cannot buy, cannot see or install private extensions, and its organization cannot be given access or shown as a publisher. All of that opens when the owner confirms; the instance keeps its token. ([#37](https://github.com/fleetbase/registry/pull/37))
- **The same install is found again.** Registering again rotates the same instance: by its current token, or by an id the install generates for itself together with its host. A host alone never matches. A revoked instance cannot come back by registering again. ([#37](https://github.com/fleetbase/registry/pull/37))
- **Limits, and little personal data.** Registrations are limited per IP address and confirmation emails per address and per instance. The email carries the instance's host name and nothing else an instance wrote. The address is erased when the link is used, declined, replaced or expires. An install can also register with no address at all. ([#37](https://github.com/fleetbase/registry/pull/37))
- **Staff see which instances have no confirmed owner.** The admin console's instances list has an "Owner not confirmed" filter and marks those instances; the address is never shown. ([#37](https://github.com/fleetbase/registry/pull/37))

---
## Works with

- Fleetbase `v0.9.0` and later. registry-bridge `0.5.0` is the first version that registers itself; older versions keep registering with a code, and nothing changes for them.
- `@fleetbase/cli` `2.0.x`

---
## Deploying

Nothing to run by hand: merging this release deploys it to qa and then to production. Two migrations run on their own when the new app task starts: `instances` gains `linked_at` (every existing instance is marked linked) and `instance_key_hash`, and the `instance_claims` table is new. Self-registration is on by default; `REGISTRY_INSTANCE_AUTO_REGISTER=false` turns it off. The limits (`REGISTRY_INSTANCE_AUTO_REGISTER_PER_MINUTE`, `_PER_DAY`, `REGISTRY_INSTANCE_CLAIM_DAYS`, `REGISTRY_INSTANCE_CLAIM_EMAILS_PER_ADDRESS`, `REGISTRY_INSTANCE_CLAIM_EMAILS_PER_INSTANCE`) do not need to be set. The confirmation email goes out through the mailer already configured.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
