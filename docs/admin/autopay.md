# AutoPay

AutoPay lets a client save a card or US bank account with Stripe and have future invoices paid automatically. Stripe stores the payment details; Project Alpha stores only Stripe IDs, the last four digits and the client's signed authorization.

AutoPay is on wherever Stripe is set up. There is nothing to configure: no client is ever charged unless they sign up themselves.

## Setup

1. In Settings, save the Stripe secret key and the webhook signing secret, as for card payments.
2. Make sure the Stripe webhook endpoint (`https://<your-domain>/stripe-webhook`) sends these events:
   - `setup_intent.succeeded` (needed for sign-ups to complete)
   - `payment_intent.succeeded`, `payment_intent.payment_failed`, `payment_intent.canceled`, `payment_intent.requires_action`
   - `charge.refunded`, `charge.dispute.created`

How the rest is decided:

- **Mode.** A live key (`sk_live_…`/`rk_live_…`) means real charges and works only when `APP_ENV` is `production` (the default). A test key runs Stripe test mode and works only on `staging`, `development` or `test`. A restored copy on staging therefore can never charge real clients. Test and live sign-ups are kept apart.
- **Stripe account.** Read from the key the first time it is needed and stored. A restricted key must allow reading the account; if the lookup fails it is retried after 10 minutes.
- **Installation ID.** Generated once and stored in the database. It travels with backups, so never run two production servers with the live key from copies of the same database (for example a standby): both would collect the same invoices. A staging copy cannot, since it only runs with a test key.

Optional overrides, normally unset: `AUTOPAY_ENABLED=false` turns AutoPay off (payments already submitted still reconcile). `AUTOPAY_MODE`, `AUTOPAY_INSTALLATION_ID` and `AUTOPAY_STRIPE_ACCOUNT_ID` replace the derived values. The older name `AUTOPAY_BETA_ENABLED` is still read.

## What the client sees and agrees to

- **Enrollment.** The client verifies their email with a one-time code, picks what AutoPay covers, and ticks an authorization that names the business, the amount basis, the timing, and every way to cancel. The exact text, its version, the time, the verified email, the IP address and the browser are recorded.
- **Confirmation.** After Stripe confirms the saved method, the client is emailed a confirmation with a link to manage AutoPay.
- **Notice before each charge.** The invoice email shows the amount, the saved method and the earliest charge date. It is sent at least 10 calendar days before the charge, and no charge happens before the due date.
- **What is covered.** Invoices finalized after enrollment in the chosen scope, including recurring service invoices. Mid-period proration invoices are not collected automatically; the client pays them as usual.
- **Skip or question.** From the invoice email the client can skip one payment or question the invoice, which holds the charge for staff review.
- **Cancel.** The client can turn off AutoPay at any time from the Manage AutoPay link in any AutoPay email or on their invoice page, or by contacting the business. Staff can also turn it off from the client page. Every change is emailed to the client and recorded in the audit log.
- **Saved method removed.** Once no authorization or unfinished payment uses a saved method, the cron job detaches it from Stripe.

## Compliance notes

This is how the feature lines up with the rules for recurring payments in the United States. It is not legal advice; check with your own counsel.

- **Regulation E (12 CFR 1005.10)** — preauthorized debits from a consumer bank account need a written or similarly authenticated authorization, and a copy for the consumer. Amounts that vary need notice at least 10 days before the payment. The consumer may stop a payment through their bank up to 3 business days before it. The authorization text and the confirmation email cover these.
- **Nacha rules** — the authorization must be clear, say how to revoke it, and be kept for two years after it ends. Authorizations are never deleted by the app; revoking only marks them revoked.
- **Card network rules** — a stored card used for recurring charges needs the cardholder's agreement to the terms and an easy online way to cancel.
- **Wisconsin** — Wisconsin has no general consumer automatic-renewal law. Wis. Stat. § 134.49 applies to business service contracts with a term of more than one year that renew automatically: the business must send a written renewal notice 15–60 days before the cancellation deadline. That concerns contract renewal, not AutoPay; check it when a long-term contract renews on its own.
- The FTC "click-to-cancel" rule was vacated in July 2025. Online cancellation is provided anyway.
