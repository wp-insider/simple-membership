# PayPal PPCP subscription answers

PayPal's answer to `GET /v1/billing/subscriptions/{id}`, captured in the PayPal sandbox on 2026-12-01 and anonymized
(buyer, payer ID, address, subscription and plan IDs replaced; the `links` arrays removed). Everything else is as PayPal sent it.

Used by [../../phpunit/tests/test-ppcp-subscription-validation.php](../../phpunit/tests/test-ppcp-subscription-validation.php),
which fakes the PayPal API call with these answers.

| File | Button | What happened |
|---|---|---|
| subscription-free-trial-unapproved.json | Free trial (0 USD for 1 day, then 10 USD a month) | The buyer opened the PayPal popup and closed it without approving. `APPROVAL_PENDING`, no `billing_info`. |
| subscription-free-trial-approved.json | Same | Fetched by the plugin at onApprove, seconds after the buyer approved. `ACTIVE`, a `TRIAL` cycle, no `last_payment`. |
| subscription-free-trial-cancelled.json | Same | The approved subscription after it was cancelled through the API. `CANCELLED`, with the same `billing_info` as when it was active. |
| subscription-regular-approved.json | No trial (22 USD, 2 cycles) | Fetched by the plugin at onApprove. `ACTIVE`, with `last_payment`. |
