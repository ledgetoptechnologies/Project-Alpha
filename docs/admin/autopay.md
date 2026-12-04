# AutoPay

AutoPay lets a client save a card or US bank account with Stripe and have future invoices paid automatically. Stripe stores the payment details; Project Alpha stores only Stripe IDs, the last four digits and the client's signed authorization.

AutoPay is off unless an administrator turns it on for an installation.

## Turning it on

1. In Stripe (live mode), add a webhook endpoint for `https://<your-domain>/stripe-webhook` (or use the existing payment webhook endpoint) with these events:
   - `setup_intent.succeeded`
   - `payment_intent.succeeded`, `payment_intent.payment_failed`, `payment_intent.canceled`, `payment_intent.requires_action`
   - `charge.refunded`, `charge.dispute.created`
2. In Settings, save the live Stripe secret key (`sk_live_…` or a restricted `rk_live_…`) and that endpoint's signing secret.
3. Set these environment variables on **both** the web and cron containers, then restart them:

   | Variable | Value |
   |---|---|
   | `AUTOPAY_ENABLED` | `true` |
   | `AUTOPAY_MODE` | `live` |
   | `AUTOPAY_INSTALLATION_ID` | A unique name for this installation, 8–64 letters, digits, `-` or `_`. Never change it once clients enroll. |
   | `AUTOPAY_STRIPE_ACCOUNT_ID` | The Stripe account ID (`acct_…`) the key belongs to. |

4. Run the migrations (the migrate container does this on start).

With `AUTOPAY_MODE` unset or `test`, AutoPay only runs with a Stripe test key and only when `APP_ENV` is `staging`, `development` or `test`. A live key never runs in test mode and a test key never runs in live mode. Test-mode and live-mode enrollments are kept apart.

To turn AutoPay off, set `AUTOPAY_ENABLED=false` and restart. Payments already submitted to Stripe still reconcile.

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
