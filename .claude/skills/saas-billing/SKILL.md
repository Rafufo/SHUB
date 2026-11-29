---
description: Implements organization tenancy, subscriptions, Stripe, add-ons, user slots, invites and entitlements.
---

Read `BILLING_TENANCY.md`.

Access rule: organization entitlement AND user permission.

Base includes 5 total active/reserved slots including Owner.
Stripe webhooks require signature and idempotency.
Never trust tenant id from client input.
Billing projection is local and updated by verified webhooks.
