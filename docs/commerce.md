# Commerce (Stripe)

Paid extensions are sold through Stripe with Connect Express accounts for publishers and hosted
Checkout for buyers. Every commerce route answers 503 until `STRIPE_SECRET` is set.

**Setup.** Set `STRIPE_KEY` (publishable, for Connect.js on the website) and `STRIPE_SECRET`.
Create two webhook endpoints in the Stripe Dashboard, both pointing at
`https://<registry>/v1/webhooks/stripe`:

- *Your account*: `checkout.session.completed`, `checkout.session.async_payment_succeeded`,
  `checkout.session.expired`, `charge.refunded`, `charge.dispute.created`, and for subscriptions
  `invoice.paid`, `invoice.payment_failed`, `invoice.finalization_failed`,
  `customer.subscription.updated`, `customer.subscription.deleted`,
  `customer.subscription.trial_will_end`.
- *Connected accounts*: `account.updated`.

Put both signing secrets in `STRIPE_WEBHOOK_SECRET`, comma-separated. After `registry:import`,
run `php artisan registry:stripe-sync` once: it reads every imported Connect account's state and
mirrors every paid price that has no Stripe price yet (checkout also does this lazily).

| Setting | Default | Meaning |
| --- | --- | --- |
| `REGISTRY_FACILITATOR_FEE_BPS` | `1000` | Fee before the first `facilitator_fees` row takes effect |
| `REGISTRY_LICENCE_MAX_ACTIVATIONS` | `5` | Seats (instances) on a paid licence |
| `REGISTRY_STRIPE_TAX` | `true` | Stripe Tax on Checkout, with the publisher's account liable |
| `REGISTRY_STRIPE_TAX_CODE`, `REGISTRY_STRIPE_TAX_BEHAVIOR` | none, `exclusive` | Product tax code; whether listing prices exclude tax |
| `REGISTRY_CHECKOUT_EXPIRES_MINUTES` | `60` | How long a Checkout Session stays open (30 to 1440) |
| `REGISTRY_CONNECT_COUNTRY` | none | One country for every new Connect account. Empty: the publisher chooses (`country` on `POST …/stripe/account`, asked on the Payouts page). Stripe cannot change an account's country, and without one it would use the platform's |
| `REGISTRY_COMMERCE_NOTIFY` | none | Comma-separated emails told about new disputes |
| `REGISTRY_SUBSCRIPTIONS` | `false` | Lets publishers price a listing as a subscription, and buyers subscribe. Off, a subscription listing cannot be bought |
| `REGISTRY_SUBSCRIPTION_GRACE_DAYS` | `3` | Days a subscription's licence outlives the paid period |
| `STRIPE_PORTAL_CONFIGURATION` | none | The customer portal configuration (`bpc_…`) buyers are sent to. Empty: the Stripe account's default one |

**How money moves.** A Checkout Session is a destination charge: the buyer pays the platform,
`application_fee_amount` (the facilitator fee in effect when the session starts, on the price
before tax) stays with Fleetbase, and the rest is transferred to the publisher's account. Every
charge is made `on_behalf_of` the publisher: the publisher is the settlement merchant, so the charge
settles in the publisher's country and a platform in one region can pay publishers in any country
Stripe supports. With Stripe Tax on, the publisher's account is also liable for tax, so the tax
collected reaches the account that files it. Platform-side Stripe
fees and losses fall on Fleetbase (`controller.fees.payer` and `losses.payments` are
`application`, as the console's accounts are today).

**Prices.** Every listing is priced and sold in USD (`Price::CURRENCY`), so sales, fees, transfers
and the finance reports are in USD; Stripe converts a publisher's USD balance to its bank account's
currency at payout. A listing still carrying another currency (an import) cannot be bought until its
publisher sets a USD price. One Stripe product per listing on the platform account, the regular
price, and the sale price as a second Stripe price; `on_sale` decides which one Checkout charges.
Stripe prices cannot change, so a new amount creates a new price and archives the old one.

**Subscription prices.** With `REGISTRY_SUBSCRIPTIONS` on, a listing can be priced as a subscription
instead of a one-time licence: a monthly plan, a yearly plan or both, and a free trial of up to 30
days. It is still one `prices` row and one Stripe product. `amount`, `interval` and
`stripe_price_id` hold the first plan (monthly when there are two, otherwise the only one);
`yearly_amount` and `stripe_yearly_price_id` hold a yearly plan offered beside a monthly one. Each
plan is a recurring Stripe price billed once per interval. A subscription has no sale price.
Changing a plan's amount replaces that plan's Stripe price only; moving a listing between one-time
and subscription replaces every price. Archived Stripe prices keep billing the subscriptions already
on them.

**Subscriptions.** Subscribing is a Checkout Session in `subscription` mode for the buyer
organization's Stripe customer (`organizations.stripe_customer_id`, created on first use; one-time
purchases need none). Every invoice is a destination charge to the publisher, made on its behalf,
with the fee as `application_fee_percent`. The rate is the one in force when the subscription
starts and it keeps that rate. The listing's trial applies the first time an organization
subscribes to the extension. An organization has one live subscription per extension (409 for a
second), and cannot subscribe while it holds a paid licence.

- *The registry's copy.* A `subscriptions` row mirrors the Stripe subscription. `Subscriptions::sync`
  is its only writer: every webhook handler fetches the subscription from Stripe and writes what
  it says now, so late, repeated and out-of-order events are harmless. Subscriptions without the
  registry's metadata (`extension_uuid`, `organization_uuid`) are ignored: the Stripe account may
  bill other products.
- *Access.* The licence follows the subscription. While it is `trialing`, `active` or `past_due`
  (Stripe is retrying the card) the licence expires 3 days after the paid period
  (`REGISTRY_SUBSCRIPTION_GRACE_DAYS`), and each renewal moves that forward. Once it is `canceled`,
  `unpaid` or `incomplete_expired` the licence expires at once. Seats stay recorded. Subscribing
  again takes up the same licence, so installed instances keep their seats.
- *Money.* Each paid invoice is a `purchases` row (`subscription_uuid`, `stripe_invoice_id`), the
  first payment and every renewal, so refunds, payouts and the finance reports read them like any
  sale. Stripe takes `application_fee_percent` on the invoice total including tax; the registry's
  fee is on the amount before tax, as for one-time sales, so `invoice.paid` refunds the difference
  of the application fee to the publisher (`meta.fee_charged`, `meta.fee_refunded`).
- *Ending early.* A dispute, or a full refund of the latest invoice, cancels the Stripe
  subscription at once and revokes the licence. Refunding an older invoice only returns the money.
- *A publisher that cannot be paid.* Stripe cannot bill a renewal whose destination account has
  lost transfers: the invoice stays a draft, nobody is charged, and Stripe keeps the subscription
  active. So when `account.updated` shows a publisher without transfers, its subscriptions are set
  to cancel at period end (`cancel_reason: publisher_payouts`), and resumed if transfers return
  first. A renewal that still fails to finalize (`invoice.finalization_failed`) ends the
  subscription.
- *A listing that stops being sold.* When staff suspend a listing, or its publisher makes it
  free, its subscriptions are set to cancel at period end (`cancel_reason: listing`), and resumed
  if it is sold again before then (unsuspended, or priced again). A change of price or plan, or a
  switch to a one-time price, leaves running subscriptions on the price they started with. A
  subscription is resumed only when nothing else stands in the way: the listing is sold and its
  publisher can be paid.
- *Reconcile.* `php artisan registry:subscriptions-sync` re-reads every subscription Stripe may
  still bill and corrects any drift. It is scheduled hourly and needs the Laravel scheduler
  (`php artisan schedule:run` every minute) or its own hourly task. Without it, a missed webhook
  is corrected only by the licence's expiry.

- *The buyer's controls.* Owners, admins and billing members of the buyer organization cancel on
  its billing page or from a console. Cancelling stops the renewal: the subscription runs to the
  end of the paid period (`cancel_at_period_end`, `cancel_reason: buyer`) and can be resumed until
  then. The buyer can resume only a cancellation they made: one set to end because its publisher
  cannot be paid, its listing is no longer sold, or staff cancelled it, cannot be resumed (409).
  An ended one is subscribed to again from the extension's page. The card and past invoices are managed in
  Stripe's customer portal, opened for the organization's customer; set
  `STRIPE_PORTAL_CONFIGURATION` to a configuration that allows the payment method and invoice
  history only, so cancelling stays with the registry.
- *Emails.* The registry sends them, to the email given at checkout or on the latest invoice
  (else the account that subscribed): a trial starting, a receipt for each paid invoice, the first failed attempt of a
  renewal, a trial about to end (Stripe's `trial_will_end`, three days before), a cancellation
  being scheduled, and the subscription ending, with the reason when the buyer did not choose it.
  If Stripe's own customer emails are on for the account, buyers get both.

Not built yet: removing a lapsed extension from a cloud company.

**Licences and seats.** A purchase gives the buyer organization one paid licence with 5 seats.
A seat is one Fleetbase instance registered to that organization: installing on an instance
takes a seat, uninstalling frees it, and every company (tenant) on that instance is covered by
the one install. Buying again adds another licence with 5 more seats; installs use the seats
of all the organization's active licences. Another registry organization buys its own licence.
Staff can change seats, revoke and reinstate licences ([Admin API](api.md#admin-api)).

## Organization routes

Personal token or website session.

| Method and path | Who | Purpose |
| --- | --- | --- |
| `GET /v1/organizations/{slug}/stripe[?refresh=1]` | members (refresh: owners, admins) | `connected`, `payout_status` (`pending`, `restricted`, `enabled`, `rejected`), `can_receive_payments`, `requirements_due`, country, default currency |
| `POST /v1/organizations/{slug}/stripe/account` | owners, admins | Create the Express account (once; 201, then 200). `country` (ISO 3166-1 alpha-2, the organization's country; required unless `REGISTRY_CONNECT_COUNTRY` is set) decides onboarding and payout currency and cannot change later |
| `POST /v1/organizations/{slug}/stripe/account-session` | owners, admins | `client_secret` and `publishable_key` for Connect.js: onboarding, account management, notification banner, payouts, tax settings and registrations |
| `GET /v1/organizations/{slug}/payouts` | owners, admins, billing | Connect status, `balance` (`available`, `pending`, `in_transit` per currency), payout `schedule`, the last 10 payouts, and `subscribers` per extension and currency: `subscribers` (live), `trialing`, `past_due`, `ending`, `mrr` (monthly recurring sales before tax and fee; a yearly plan counts a twelfth, trials are not counted) |
| `GET /v1/organizations/{slug}/payouts/transactions?from=&to=&status=&extension=&page=` | owners, admins, billing | Sales of the organization's extensions: `gross`, `fee`, `net`, `tax`, `refunded`, `status`, `customer`; `totals` per currency, leaving out refunded sales |
| `GET /v1/organizations/{slug}/payouts/transactions.csv` | owners, admins, billing | The same sales (same filters) as CSV |
| `GET /v1/organizations/{slug}/billing/purchases` | owners, admins, billing | What the organization bought: amount, tax, who bought it, status, Stripe receipt URL, licence |
| `GET /v1/organizations/{slug}/billing/licences` | members | Licences with seat use and the instances activated on each; `subscription` on a subscribed one |
| `GET /v1/organizations/{slug}/billing/subscriptions` | owners, admins, billing | The organization's subscriptions, live ones first: `status`, `interval`, `amount`, `current_period_end`, `trial_ends_at`, `cancel_at_period_end`, `cancel_reason`, `ended_at`, the latest `receipt_url`, `extension`, `licence` |
| `POST /v1/organizations/{slug}/billing/subscriptions/{id}/cancel` | owners, admins, billing | Stop the renewal; it ends with the paid period. 409 once it has ended |
| `POST /v1/organizations/{slug}/billing/subscriptions/{id}/resume` | owners, admins, billing | Undo a pending cancellation the buyer made. 409 if it has ended, or was set to end for another reason (`publisher_payouts`, `listing`, `staff`) |
| `POST /v1/organizations/{slug}/billing/portal` | owners, admins, billing | `url` of a Stripe customer portal session that returns to `/account/billing/{slug}`. 409 if the organization never subscribed |
| `POST /v1/purchases/checkout` | owners, admins, billing of the buyer | Website checkout: `extension`, `organization`, and for a subscription optionally `interval` (`month` or `year`; the first plan is the default). Returns a hand-off (the object shown under [Instance checkout](#instance-checkout)); Stripe returns the buyer to `/account/billing/{slug}?handoff=` |
| `GET /v1/purchases/{handoff}` | members of the buyer | The hand-off |

## Staff finance and refunds

Admin routes: the `review` scope and membership of an `is_staff` organization.

The finance view reads the registry's own `purchases`, not Stripe, so it works without Stripe
and matches what the webhooks recorded. A purchase counts in the range its sale date falls in,
with its refunds and dispute, so a November refund of an October sale changes October. Amounts
are minor units per currency. Every bucket carries:

| Field | Meaning |
| --- | --- |
| `sales`, `gross` | Purchases and `amount_total` (tax included) |
| `refunds`, `refunded` | Purchases with a refund, and `meta.amount_refunded` (all of `gross` when `refunded` without it) |
| `fee`, `fee_refunded`, `fee_revenue` | `fee_amount`; the fee returned on refunds, in proportion to the amount refunded (`refund_application_fee`); fee less fee returned |
| `publisher_net` | `net_amount` less the publisher's share of refunds (the reversed transfer) |
| `disputes`, `disputed` | Purchases with `meta.dispute`, and the disputed amount. Not subtracted: the outcome is decided in Stripe |

| Method and path | Purpose |
| --- | --- |
| `GET /v1/admin/finance?from=&to=` | `totals` per currency, `months` per month and currency, `publishers` per organization and currency (highest fee revenue first). Default range: the last 12 months including this one. `subscriptions` is outside the range: live subscriptions now, per currency, with `subscribers`, `trialing`, `past_due`, `ending`, `mrr` and `fee_mrr` (Fleetbase's fee on `mrr`, at each subscription's own rate) |
| `GET /v1/admin/finance/purchases?from=&to=&status=&publisher=&extension=&page=` | Purchases newest first: publisher, customer, gross, fee, net, `refunded`, `fee_refunded`, `refundable` (what is left; 0 while disputed), `dispute`, Stripe ids |
| `GET /v1/admin/finance/monthly.csv?from=&to=[&by=publisher]` | One row per month and currency (and publisher), the fields above in major units |
| `GET /v1/admin/subscriptions?status=&publisher=&extension=&customer=&page=` | Subscriptions newest first: extension, publisher, customer, plan, `fee_rate_bps`, state, `cancel_reason`, Stripe ids. `status` is `live` (the default), `ending` (live and set to cancel), `ended`, `all`, or one of Stripe's statuses |
| `POST /v1/admin/subscriptions/{id}/cancel` | `now` (boolean), `note`. Without `now` it stops renewing and ends with the paid period; with it, it ends at once and its licence expires. Nothing is refunded: refund the invoice separately when one is due. Sets `cancel_reason: staff`, which the buyer cannot resume; records `subscription.cancelled_by_staff`. 409 once it has ended |
| `POST /v1/admin/purchases/{id}/refund` | `amount` (minor units, defaults to what is left), `reason` (`requested_by_customer`, `duplicate`, `fraudulent`), `note`. Creates a Stripe refund on the payment intent with `reverse_transfer` and `refund_application_fee`, so the publisher and Fleetbase each give back their share; records `purchase.refund_requested`. Answers 202: the purchase turns `refunded` and its licence `revoked` when `charge.refunded` arrives. 409 when already refunded or disputed (answer disputes in the Stripe Dashboard), 422 above what is left, 502 when Stripe refuses |

Refund from the Finance page (`/review/finance`) rather than the Stripe Dashboard: a Dashboard
refund does not reverse the transfer or return the fee unless both boxes are ticked.

## Webhooks

`POST /v1/webhooks/stripe` checks the `Stripe-Signature` header against each secret (400 when
none matches or the timestamp is more than 5 minutes off) and stores each event id once in
`events.external_id`, in the same transaction as its effects: a redelivery answers
`{"status": "duplicate"}` and a failure answers 500 with nothing written, so Stripe's retry is
safe.

| Event | Effect |
| --- | --- |
| `checkout.session.completed` (paid), `checkout.session.async_payment_succeeded` | Purchase (`amount_total`, `fee_amount` from the PaymentIntent's application fee, `net_amount` = total − fee, tax and subtotal in `meta`, receipt URL from the charge), a `paid` licence with 5 seats, the hand-off `complete`, a receipt email to the buyer |
| `checkout.session.expired` | The hand-off `expired` |
| `charge.refunded` | Full refund: purchase `refunded`, licence `revoked` (new installs and updates stop; running instances keep their seat). Partial refund: `meta.amount_refunded` only |
| `charge.dispute.created` | Purchase `disputed` with the dispute in `meta`, licence `revoked` (`revoked_reason: disputed`; staff reinstate it if the dispute is won), email to `REGISTRY_COMMERCE_NOTIFY` |
| `account.updated` | The organization's `payout_status` and `meta.stripe`. Its subscriptions are set to cancel at period end when it loses transfers, and resumed when it regains them |
| `checkout.session.completed` in `subscription` mode | The subscription and its licence, the hand-off `complete` with `subscription`; an email when a trial starts |
| `invoice.paid` | One purchase per paid invoice, with the fee corrected to the amount before tax; the licence's expiry moves to the new period; a receipt email. A zero invoice (a trial starting) records nothing |
| `invoice.payment_failed` | The subscription `past_due`; access continues while Stripe retries. An email on the first attempt |
| `invoice.finalization_failed` | The subscription is cancelled: the renewal cannot be billed |
| `customer.subscription.updated`, `customer.subscription.deleted` | The subscription as Stripe has it now: status, period, pending cancellation. An ended subscription expires its licence. An email when a cancellation is scheduled and when it ends |
| `customer.subscription.trial_will_end` | The same sync, and an email that the trial ends soon unless it is set to cancel |

## Instance checkout

This is the contract [registry-bridge](https://github.com/fleetbase/registry-bridge) follows.

A console buys a paid extension for its instance's organization in four steps. All calls use the
instance token (`Authorization: Bearer flbi_…`).

1. **Start.** `POST /v1/instances/me/purchases/checkout`

   ```json
   {
     "extension": "route-optimizer",
     "return_url": "https://console.example.com/extensions/purchased",
     "cancel_url": "https://console.example.com/extensions",
     "email": "ops@example.com"
   }
   ```

   `extension` is a slug, `ext_` id or package name. `return_url` (http or https) is where Stripe
   sends the operator after paying; `cancel_url` defaults to it. Both must be on the host the
   instance registered (`instances.host`) or its domain: an instance registered as `api.acme.com`
   may use `api.acme.com`, `acme.com` or `console.acme.com`; `localhost` and IP addresses match
   only themselves (any port). `email` prefills Checkout and is optional. For a listing sold as a
   subscription, also send `"supports": ["subscriptions"]` (a console that does not is refused
   with 422, so an older console cannot start a subscription behind a Buy button) and optionally
   `"interval": "month"` or `"year"` to choose the plan; the listing's first plan is the default.
   Answers `201`:

   ```json
   {
     "handoff": "chk_x1y2z3a4b5",
     "status": "open",
     "source": "instance",
     "mode": "payment",
     "extension": { "id": "ext_…", "slug": "route-optimizer", "name": "Route Optimizer" },
     "organization": { "id": "org_…", "slug": "globex", "name": "Globex" },
     "amount": 4900,
     "currency": "USD",
     "url": "https://checkout.stripe.com/c/pay/cs_…",
     "expires_at": "2026-10-24T13:00:00.000000Z",
     "completed_at": null,
     "purchase": null,
     "subscription": null,
     "created_at": "2026-10-24T12:00:00.000000Z"
   }
   ```

   `amount` is the price before tax (the sale price while a sale is on). Refusals use the usual
   `{"errors": [...]}` envelope: 404 unknown extension; 409 when the organization publishes the
   extension; 422 when a return URL is off the instance's host, the extension is not published,
   is free, does not match the instance's hosting kind, or the publisher cannot take payments yet;
   503 when the registry has no Stripe configuration; 502 when Stripe refuses. An organization
   that already holds a licence may buy again: each purchase is another licence with 5 more seats.

   A subscription checkout answers `"mode": "subscription"` with `amount` as the plan's price
   per period. It is refused with 409 when the organization already subscribes to the extension
   or holds a paid licence for it, and with 422 when the listing has no such plan.

2. **Redirect** the operator's browser to `url` (a full-page redirect; Checkout cannot be framed).

3. **Return.** Stripe sends the operator to `return_url` with `handoff=<id>` appended
   (`…/purchased?handoff=chk_x1y2z3a4b5`), or to `cancel_url` with `handoff` and `cancelled=1`.
   The return proves nothing about payment.

4. **Poll** `GET /v1/instances/me/purchases/{handoff}` (any checkout of the instance's
   organization) every 2 seconds, showing *Finalizing*, until `status` is no longer `open`:

   - `complete`: `purchase` is set, with `status`, `amount_total` (with tax), `amount_tax`,
     `receipt_url` and `licence` (`kind: paid`, `max_activations`). Install as usual; the install
     claims a seat.
     A subscription checkout completes with `subscription` set: `status` (`trialing` or
     `active`), `interval`, `amount`, `current_period_end`, `trial_ends_at`,
     `cancel_at_period_end` and `licence`. Its `purchase` is the first paid invoice and is null
     while a trial runs, so read the licence from `subscription`.
   - `expired`: the session ran out (or `expires_at` passed) without payment. Offer to start again.

   The webhook usually lands within seconds. If it has not after about a minute, tell the
   operator the purchase will appear once Stripe confirms it; the licence arrives by webhook even
   if the console tab is closed, and `GET /v1/instances/me` lists it.

**Subscriptions from a console.** The same instance token manages the subscriptions of its
organization; the registry does not know which console user is asking, so the console decides who
may.

| Method and path | Purpose |
| --- | --- |
| `GET /v1/instances/me/subscriptions` | The organization's subscriptions, as on the billing page. Each licence in `GET /v1/instances/me` also carries a `subscription` block (`status`, `interval`, `amount`, `currency`, `current_period_end`, `trial_ends_at`, `cancel_at_period_end`, `ended_at`) |
| `POST /v1/instances/me/subscriptions/{id}/cancel` | Stop the renewal; it ends with the paid period |
| `POST /v1/instances/me/subscriptions/{id}/resume` | Undo a pending cancellation |
| `POST /v1/instances/me/billing/portal` | `return_url` (required, on the instance's host like the checkout URLs). Answers `url`, a Stripe customer portal session for the card and invoices |
