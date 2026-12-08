# PayPal Standard: a notice that can't be confirmed with PayPal is not resent

Decided: 2026-12-08. Area: payments, PayPal Standard (classic IPN) only.

## Behavior

When PayPal Standard sends a payment notice (IPN), the plugin first sends it back to PayPal to confirm it is genuine. If that request fails (a timeout, a DNS or SSL problem, or PayPal is briefly unavailable), the notice is dropped, but the plugin still answers PayPal with a normal "OK" status. PayPal does not send the notice again.

Depending on the notice, this means:
- A new payment: the buyer has paid but no member account is created.
- A renewal payment: the payment is not recorded and the member's access is not extended.
- A cancellation or refund: the member is not deactivated.

Nobody gets access without paying, and a buyer can't cause this on purpose. It only happens when the site's request to PayPal fails at that moment.

## Why we keep it

- PayPal Standard is being phased out, so we are not changing its IPN handling.
- It is rare (it needs a network failure during the confirmation), and it fails closed for new payments.

## Where

- `validate_ipn_using_remote_post()` in `simple-membership/ipn/swpm_handle_pp_ipn.php`: a connection error and a not-genuine reply both return false.
- The end of the same file, and `swpm_ipn_listener()` in `simple-membership/classes/class.swpm-wp-loaded-tasks.php`: the script ends with a normal "OK" status either way.

## Raise it again if

- PayPal Standard is kept (not phased out) and members report payments that were not applied.
- The fix is wanted: answer with an error status (for example 503) only when the request to PayPal fails, so PayPal resends the notice; keep "OK" for notices PayPal says are not genuine. Tests first, since it is payment code. Retries are safe because a payment that was already handled is skipped.
