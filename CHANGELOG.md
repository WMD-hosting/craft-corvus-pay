# Release Notes for CorvusPay

## 1.0.3 - 2026-12-28 [CRITICAL]

> {warning} Security release. Earlier versions can mark an order paid that CorvusPay never charged.

### Fixed
- The success post-back accepted a signature that did not come from CorvusPay, so an unpaid order could be marked paid.
- The amount recorded is the one CorvusPay charged, read from the status API, instead of the amount of the order's last transaction. Without a client certificate it is the smallest amount the customer was sent to pay for that order.
- A payment the status API reports as declined, voided or refunded is not recorded as paid, whatever the post-back says.
- A repeated success post-back for one order recorded a second successful transaction. Post-backs are serialised per order, and one for an order that already has a CorvusPay success records nothing and sends the customer to the return URL. A cancel post-back for a paid order no longer sends the customer to the cancel page.
- `completePurchase()` reported success without looking at the order, so Commerce's complete-payment URL could record a payment CorvusPay never confirmed, or count a confirmed one twice. It now reads the status API under the same per-order lock: an authorized payment is recorded once, an already recorded one gets "processing", anything else a failure.
- The cancel post-back was not authenticated: any anonymous POST with an order number recorded a failed transaction on that order. CorvusPay signs the cancel post like the success one, so it is now verified the same way and an unsigned or wrongly signed one is refused with 400. Both post-backs are refused while the store secret is unset.

## 1.0.2 - 2026-09-20

### Fixed
- The settings page printed the post-back URLs with the control-panel prefix; they are site action URLs.

## 1.0.1 - 2026-09-20

### Fixed
- Default test checkout URL is https://wallet.test.corvuspay.com/ (the former test-wallet host no longer resolves).

## 1.0.0 - 2026-09-20

First public release, after two years in production on Croatian stores.

- Hosted-checkout gateway for Craft Commerce 5 with signed POST redirect, post-back verification and status read-back over the merchant API.
- Installments: fixed, flexible, tiered by amount, dynamic per card brand.
- Refunds and partial refunds from the order's Transactions tab.
- Settings accept environment variables and aliases for the secret, store ID and certificate paths.
- Croatian translations for the control panel.
