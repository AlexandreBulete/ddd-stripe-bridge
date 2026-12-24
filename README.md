# ddd-stripe-bridge

Stripe as a payment method of
[`alexandrebulete/ddd-payment-bundle`](https://github.com/AlexandreBulete/ddd-payment-bundle):
the buyer pays on a Stripe Checkout page, refunds go through the Stripe API,
Stripe's webhook is checked by its signature. Plain HTTP calls
(`symfony/http-client`), no SDK.

## Install

```bash
composer require alexandrebulete/ddd-stripe-bridge
```

The Flex recipe registers the bundle and the two environment variables:

```dotenv
STRIPE_SECRET_KEY=        # sk_test_… / sk_live_…; empty: Stripe is not offered
STRIPE_WEBHOOK_SECRET=    # whsec_… of the webhook endpoint below
```

A restricted key works too, allowed to write Checkout Sessions and Refunds.

## At Stripe's

Create a webhook endpoint at `https://<site>/payment/stripe/webhook` with these
events:

- `checkout.session.completed`
- `checkout.session.async_payment_succeeded`
- `checkout.session.async_payment_failed`
- `checkout.session.expired`
- `refund.created`
- `refund.updated`
- `refund.failed`

Its signing secret goes in `STRIPE_WEBHOOK_SECRET`. Each endpoint has its own:
test mode, live mode and the CLI's `stripe listen` are three different
secrets.

Locally, the CLI forwards the events:

```bash
stripe listen \
  --events checkout.session.completed,checkout.session.async_payment_succeeded,checkout.session.async_payment_failed,checkout.session.expired,refund.created,refund.updated,refund.failed \
  --forward-to https://<local-site>/payment/stripe/webhook
```

## What it does

- **Payment page**: Stripe Checkout at the site's price, in the buyer's
  language. It can ask the billing address, a VAT number and a phone number
  (`CheckoutPage`). The payment's id is the idempotency key: a page opens
  once per payment.
- **Payment**: confirmed by `checkout.session.completed` (or
  `async_payment_succeeded` for a delayed method such as a bank debit), with
  what Stripe knows of the buyer and the PaymentIntent, by which refunds name
  the money.
- **Refund**: `POST /v1/refunds` on the PaymentIntent, with the reason Stripe
  knows (`duplicate`, `requested_by_customer`) and the site's refund id in the
  metadata; that id is the idempotency key. A refund made in the Stripe
  dashboard reaches the site by `refund.created`.

## Licence

MIT
