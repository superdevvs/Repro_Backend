# Listing Studio early access

The dashboard presents the video after a weekly check-in finishes. When no question is due, the Studio offer can appear on its own. When the offer is due at login, the booking prompt is suppressed for that login. Otherwise its usual eligibility rules apply. Closing the video opens the offer. Dismissing the offer starts a 24-hour cooldown. After three dismissals, the account stops receiving this campaign.

## Offer

New Starter subscribers pay $4.90 for the first month and receive the full $60 monthly editing credit. Renewal is $49 per month. The offer applies to the dedicated checkout launched from the splash. Regular Studio checkout, upgrades, staff billing, trials, Pro and Studio prices remain unchanged.

Clients can start promotional checkout through December 31, 2026 Eastern. At midnight on January 1, 2027 the server refuses new promotional sessions and withholds open checkout URLs even when a response arrives late. A session always keeps its $4.90 amount. Expiry never switches a client to a $49 first payment. A regular checkout requires a separate purchase decision.

## Midnight cleanup

[Stripe requires at least 30 minutes for a new session](https://docs.stripe.com/api/checkout/sessions/create). The server requests no more than one hour and caps expiry at midnight where possible. Requests in the final 30 minutes and 30 seconds include a 30-second allowance for clock and network delay. Laravel starts closing those open sessions at midnight using [Stripe’s expire operation](https://docs.stripe.com/api/checkout/sessions/expire).

The scheduler runs `listing-studio:expire-early-access` every minute from 00:00 through 00:34 Eastern on January 1, 2027. Both command and worker reject execution outside that window. Keep `schedule:run` and the database connection’s default queue running. Each attempt has a unique job and a stable [idempotency key](https://docs.stripe.com/api/idempotent_requests). Later sweeps rediscover slow or missing create responses using the saved customer and attempt ID. They never create another checkout. An ambiguous lookup waits for a later sweep.

Only client-initiated Starter subscription attempts for this campaign and the configured Studio Stripe account and mode qualify. The worker independently verifies the Stripe account, session, customer, attempt, price, discount and total before expiring an open, unpaid session. A fresh provider read determines the result, including when expiry and payment race. Signed webhooks remain responsible for successful activation and the full monthly credit even after the deadline. Removing the coupon prevents new offers while allowing existing sessions to be closed.

An exact wall-clock stop at Stripe cannot be guaranteed. An already-open session can still complete before the expiry call arrives. Scheduler delay, service outages or failed verification can leave it usable until Stripe’s original expiry, up to 30 minutes and 30 seconds past midnight. Keep the Stripe account, mode, key and webhook available for reconciliation. Check worker failures and the read-only payment reconciliation report before retrying any uncertain payment.

## Activation

1. Apply the check-in and offer dismissal migrations with the application release. Leave `LISTING_STUDIO_EARLY_ACCESS_COUPON` unset until the offer is ready.
2. In the Listing Studio Stripe account and matching mode, use a 90 percent coupon with duration `once` applicable to Starter. Use the Stripe coupon ID, not a public promotion code. Configure `LISTING_STUDIO_EARLY_ACCESS_COUPON` and refresh cached configuration. Existing Studio paid services, checkout, webhook and Stripe settings must also be enabled.
3. Verify in Stripe test mode with a new client. Confirm the Checkout page shows $4.90 due now, $49 monthly thereafter and the expected Stripe account. Check the return to the Studio tab and verify a single $60 credit grant after the signed webhook. Repeat the webhook to check duplicate protection. Confirm normal billing still displays the original prices. A return URL alone never activates the subscription.
4. Set the matching live coupon ID only for an authorized release. To stop new offers, unset the variable and refresh configuration. Preserve existing payment records and webhook handling.

See [Stripe subscription discounts](https://docs.stripe.com/billing/subscriptions/coupons) for coupon duration and Checkout parameters.
