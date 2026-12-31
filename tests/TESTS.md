# Plugin Tests: what is covered

This file lists what the **Plugin Tests** GitHub Actions workflow checks, and what isn't covered yet.
Update it in the same commit when you add or change a test.

## How to run

GitHub > Actions > **Plugin Tests** > Run workflow. Choose the branch and tick the test groups to run (all are ticked by default).
The workflow file is [.github/workflows/tests.yml](../.github/workflows/tests.yml).

| Group | What it is | PHP versions | Files |
|---|---|---|---|
| Lint | PHP syntax check of the plugin and the test files (the Stripe and Braintree libraries are skipped) | 7.4, 8.5 | (in the workflow) |
| Security scripts | Standalone scripts that load plugin files with stand-ins for the WordPress functions (no database) | 7.4, 8.4 | [security/](security/), run by [bin/run-security-tests.php](bin/run-security-tests.php) |
| PHPUnit | Tests with the WordPress test library and a real database | 7.4, 8.4 | [phpunit/](phpunit/) |
| Endpoint tests | A real WordPress site with the plugin: sends PayPal IPN, Stripe webhook and email activation requests over HTTP and checks the database | 7.4, 8.4 | [e2e/](e2e/) |

Which group a new test belongs in:
- The code runs from an incoming request (IPN, webhook, a link the member clicks) and ends with `exit` or `wp_die()`: **Endpoint tests**.
- Plugin functions and classes that need WordPress and the database: **PHPUnit**.
- A small check of one function, with no database: **Security scripts** (PHPUnit is usually better for new tests).

The older Docker setup in this folder ([readme.md](readme.md), [composer.json](composer.json), [phpunit.xml.dist](phpunit.xml.dist)) is not run by the workflow.

---

## Endpoint tests ([e2e/run-endpoint-tests.php](e2e/run-endpoint-tests.php))

The site is set up with WP-CLI. The workflow installs a fixed WP-CLI version (2.12.0), because the latest one, installed by setup-php's `tools: wp-cli`, wasn't installed on PHP 7.4 (the job failed with `wp: command not found`). [e2e/setup-site.php](e2e/setup-site.php) creates the level, the button and the members.
[e2e/mu-plugin-fake-paypal-verification.php](e2e/mu-plugin-fake-paypal-verification.php) answers PayPal's IPN verification request (VERIFIED, or INVALID for the rejection test).
It also saves the member ID of the last `swpm_payment_refunded` action, for the refund checks.
The Stripe events are signed with a test signing secret. IPNs are made from the anonymized fixtures in [fixtures/paypal-ipn/](fixtures/paypal-ipn/).

**PayPal Standard IPN (Buy Now)**
- A verified IPN creates the transaction record.
- A new buyer gets a member who needs to complete the registration, with the checkout token hash saved (browser proof for the registration link).
- A duplicate IPN (same txn_id) is ignored.
- A payment matched to an existing member by email is recorded, but doesn't get the browser proof.
- Rejected: another PayPal account (receiver email), an amount lower than the price, an IPN PayPal doesn't verify.

**Stripe webhooks**
- A renewal (`invoice.payment_succeeded`) of a subscription created on this site is recorded, linked to the member and updates the member's access start date (HTTP 200).
- A renewal of another site's subscription (same Stripe account) is ignored.
- A webhook with a wrong signature is rejected (HTTP 400) and nothing is saved.
- A cancellation (`customer.subscription.deleted`) deactivates the member of a no-expiry level and updates the agreement record's status.
- A full refund (`charge.refunded`) of a one-time payment marks it Refunded and deactivates the member.
- Stripe Legacy subscriptions (the member's subscr_id and the checkout record's txn_id are the customer ID), found by the customer ID:
  a renewal is recorded, linked to the member and updates the access start date; a cancellation deactivates the member and updates the checkout record's status;
  a refund of a renewal payment marks it Refunded and deactivates the member.

**Email activation**
- A wrong activation code doesn't activate the account and shows the "invalid or expired" message.
- No member enumeration: a wrong code, a member ID that doesn't exist, an active member, no code and a used link all get the same response.
- The correct code activates the account, and the code is deleted once it's used.
- The resend activation email request shows the same message for a missing member and an active member.

**Registration form** (level-specific forms, `[swpm_registration_form level=N]`, submitted the way a browser does)
- The form has the level fields; a normal registration creates a member of the form's level, and the WP user gets the level's role.
- A changed level (the Editor level, with the free level's hash) is rejected: no member, no WP user.
- With two different level values (`membership_level` and `swpm_membership_level`), the member doesn't get the Editor level or role.
- A level with the Administrator role never creates an administrator.
- Completing a paid registration (the link sent after the payment) saves the username, keeps the paid level and gives the level's role.
- A level hash made with the old method (MD5 of swpm_private_key_one and the level, from the 4.8.9 security report) is rejected.

**Registration form: the paid form's level hash** (from the 2026-12-23 report on 4.9.4; the last section of the endpoint tests)
- The level fields of a paid registration form, posted without the link's member ID and code, are rejected and create no member and no Editor WP user: for a buyer who has completed the registration, and for one who hasn't yet.
- That buyer can still complete the paid registration with the link afterwards.
- A level hash in the 4.9.4 format (HMAC of the level only, the hash buyers already have) is rejected.
- The paid form's level hash includes the member ID and the registration code (see SwpmUtils::get_paid_registration_level_hash()). Before that fix, the 6 rejection checks (tests 51 to 53) failed.

**PayPal Standard: member ID (swpm_id) in the custom field** (Buy Now and subscription fixtures; the bad value is from the Patchstack stored XSS report)
- A logged-in member's ID: Buy Now renews that member; a subscription's first payment and signup are recorded with that member ID and renew the member; no other member is created for the PayPal email.
- A subscription refund marks the payment Refunded, deactivates the member and passes the member ID to `swpm_payment_refunded`; a cancellation updates the agreement record's status.
- An invalid member ID is ignored, never saved: Buy Now and a subscription signup give the buyer a member account and the record has its ID; a subscription payment is recorded with the subscription's member; a refund and a cancellation still find and deactivate the subscription's member.

**PayPal Standard: the subscription terms and the currency** (signup and payment fixtures changed the way a buyer can change the subscribe form; from the 2026-12-07 security report, part 1)
- A subscription signup must match the button: a lower amount, another currency, a longer billing period, fewer payments, a trial the button doesn't have, a cheaper or longer trial create no member and no agreement record. A lower amount with another member's ID in the custom field doesn't change that member.
- A signup with the button's paid trial is accepted.
- A subscription with unlimited payments (its own live fixtures, bought logged out; PayPal sends no `recur_times`): the first payment is recorded, and the signup creates the member and the agreement record. A signup with a number of payments added is rejected. A renewal payment is recorded with the member's ID, updates the access start date and activates an expired member.
- A Buy Now payment and a subscription payment in another currency than the button's are rejected.

**Admin roles: delegated managers** (the "Admin Dashboard Access Permission" setting is lowered to Contributors, like in the two Wordfence privilege escalation reports; the tests log in and submit the dashboard forms)
- A Contributor with the plugin's dashboard can't: create a level with the administrator role (or a role with `promote_users`); move a member, their own record included, to a level with the administrator role; bulk move members to level 1 or to such a level; create a payment button for level 1 or such a level. Their WP user never becomes an administrator.
- They can still create a level with a normal role, move a member or bulk move members to a normal level, and create a payment button for a normal level.
- The site owner (administrator) can still create a level with the administrator role and move a member to it. Nobody can bulk move members to level 1.

**Admin roles: a delegated manager edits a member without changing the level** (from the 2026-12-28 report on 4.9.5)
- With the level unchanged, a Contributor with the plugin's dashboard can't set a new password or a new email on a member linked to an administrator: the WP user and the member record keep their password and email.
- The same for a member linked to a WP user with an admin power (`promote_users`), and for a member of a level with the administrator role.
- They can still set a new password on a normal member (the WP user's password changes too). The site owner can still set a new password on the member linked to an administrator.
- The member edit checks `SwpmMemberUtils::current_user_can_edit_member()` before saving. Before that fix, the 4 refusal checks (tests 54 and 55) failed.

**Admin AJAX actions: the debug log reset** (from the 2026-12-28 WordPress.org report on 4.9.5)
- A Subscriber can't reset the debug logs with the nonce from their own profile page. Before the fix, this check (test 57) fails.
- A delegated manager (a Contributor with the plugin's dashboard) can still reset them from the settings page.

**HTML saved from the dashboard forms** (the WordPress 7.2 `wp_kses()` change, 2026-12; the last section of the endpoint tests)
- A direct email keeps its image, link, inline style, quotes and a real backslash, has no extra backslashes, and loses a script tag and an `onerror` attribute. Saving it again from the editor changes nothing. The body is saved with "View Recipient List", so sending the email isn't tested.
- The warning message for an existing subscription keeps its link, quotes and backslash on a Stripe subscription button (created and edited) and a new PayPal subscription button (edited only, because creating one sends requests to PayPal). Editing the button again changes nothing, also when an attribute has escaped quotes in its text (this failed on every WordPress version before the edit field used `esc_textarea()`).
- On WordPress 7.2, these checks fail without the fix (the slashes must be removed before `wp_kses_post()`).

**The default account status settings saved as an empty value** (from the 2026-12 forum report about blank statuses)
- The first wp-admin page of a new install without a Stripe signing secret (the Stripe notice check saves the settings there) doesn't save the two status settings as empty.
- With an empty "Default Account Status", a front-end registration and a member added in the dashboard are active. With Pending, a registration is pending.
- Saving the General Settings tab keeps the selected values.
- The renewal payments and new paid members are in PHPUnit (test-default-account-status.php).

## PHPUnit ([phpunit/tests/](phpunit/tests/))

**Plugin smoke test** (test-plugin-smoke.php)
- The plugin loads, activation creates the tables and saves the DB version and default settings.
- The main shortcodes are registered, the login form renders for a visitor, the registration form shortcode runs.
- The thank you page doesn't show a paid registration link based on the IP address.

**Admin AJAX actions: nonce and permission** (test-admin-ajax-permissions.php, from the 2026-12-28 WordPress.org report on 4.9.5)
- A Subscriber with a valid nonce can't dismiss the feedback notice or the old Stripe API version notice, reset the debug logs or the login events, or run the PayPal onboarding callback (refused before any PayPal API request).
- An administrator can do all of these. The feedback notice also needs the nonce that the notice's own script sends.
- Before the fix, the 5 Subscriber tests and the 2 feedback notice nonce tests fail.

**Default account status settings** (test-default-account-status.php, from the 2026-12 forum report about blank statuses after a Stripe renewal)
- "Default Account Status After Payment" empty or missing: a renewal payment and a new member created by a payment get the active status. Active, Pending and Inactive are kept.
- The `swpm_account_status_for_subscription_start_date_update` filter gets "active" for an empty setting, and its value is still used.
- The General Settings sanitize callback saves "active" for a missing or empty status, keeps a selected status, and still saves an unchecked checkbox as empty.

**Visitor IP address and the failed login attempt limit** (test-ip-address.php, from the terminalstate follow-up, 2026-12)
- Default ("Automatic", also for an unknown setting value): a visitor connecting directly gets REMOTE_ADDR, and the Client-IP, X-Forwarded-For and CF-Connecting-IP headers are ignored. Through Cloudflare (REMOTE_ADDR in Cloudflare's ranges, IPv4 and IPv6) CF-Connecting-IP is used; through a private or local address (the site's own load balancer) the last X-Forwarded-For address is used; a missing or invalid header falls back to REMOTE_ADDR. The `swpm_cloudflare_ip_ranges` filter changes the ranges.
- "Direct connection only" ignores the headers even from Cloudflare. A chosen header: X-Forwarded-For uses the last address (the one the proxy added), CF-Connecting-IP and X-Real-IP work; a missing header or a value that isn't an IP address uses REMOTE_ADDR. An invalid or missing REMOTE_ADDR gives an empty string. The `swpm_get_user_ip_address` filter still applies.
- The IP range matching: the edges of an IPv4 and an IPv6 range, different IP versions and bad values; private address detection.
- A visitor who sends a new forwarded address on each attempt is still locked out; sending another visitor's address doesn't lock that visitor out.

**Failed login attempt limit: the lockout period** (test-login-limit-lockout.php)
- During the lockout a correct password is refused with the lockout message, on the WordPress login (`authenticate` filter) and on the plugin's member login; the failed attempts are not cleared.
- A wrong password during the lockout gets the lockout message too.
- A correct password before the limit, or after the lockout period, logs in and clears the failed attempts. Another visitor isn't locked out; nothing is locked out when the limiter is off.

**PayPal PPCP subscription checkout validation** (test-ppcp-subscription-validation.php; the PayPal API answers are real sandbox answers in [fixtures/paypal-ppcp/](../fixtures/paypal-ppcp/), from the two 2026-12 reports)
- An approved (ACTIVE) subscription is accepted: a free trial (the trial info is saved, trial amount 0) and a regular one.
- A free-trial subscription that was never approved (APPROVAL_PENDING) or was cancelled before the onApprove request is rejected, so no member is created.
- Other statuses (SUSPENDED, EXPIRED, APPROVED, none) and a cancelled regular subscription are rejected.

**PayPal PPCP: order and subscription IDs from the browser** (test-ppcp-order-and-ids.php; the order answers are made from PayPal's documented format, see [fixtures/paypal-ppcp/README.md](../fixtures/paypal-ppcp/README.md); from the 2026-12-07 security report, part 2)
- The fake PayPal API handles the address like a real HTTP client and PayPal: it drops a `#...` fragment and resolves `../`.
- Buy Now: a paid order gives the level and saves the capture ID; the same order again doesn't give another member the level.
- Rejected: an order ID with `#x` (the same paid order to PayPal, a new ID to the plugin), a capture PayPal refused (already captured), an order ID with a path (no PayPal request at all), also on the card checkout (ACDC) capture.
- Subscriptions: a used subscription ID with `#1` is rejected like the plain ID; a subscription ID with a path makes no PayPal request; a valid ID is still accepted.
- The PayPal API addresses encode the ID (get and cancel a subscription, get and capture an order).

**PayPal PPCP subscription checkout: the amount and currency saved** (test-ppcp-subscription-amount.php; runs the whole onApprove request for an existing member, with the sandbox answers in [fixtures/paypal-ppcp/](../fixtures/paypal-ppcp/); from the 2026-12-26 security report on 4.9.5)
- A normal checkout saves the amount paid (22 USD) on the payment record and passes it, with the currency, to the `swpm_payment_ipn_processed` hook.
- When the browser sends another amount (10000) or currency (JPY), the checkout still succeeds, but the payment record and the hook get PayPal's amount and currency.
- A free trial checkout (nothing paid) with an amount from the browser saves 0 and passes 0 to the hook.
- The fix takes the amount and currency from the PayPal API answer after the validation (`verified_payment_info`); before it, the changed amount, changed currency and free trial tests failed. A paid trial case needs a captured sandbox answer (not in the fixtures yet).

**The current page address and the payment button block** (test-current-page-url-brackets.php, from the 2026-12 Patchstack report on 4.9.1)
- `get_current_page_url()` encodes `[` and `]` as `%5B` / `%5D` on the default port, with HTTPS, on another port and from `SCRIPT_URI`; a normal address is unchanged.
- A page with the payment button block for a Stripe Buy Now or Stripe subscription button, opened with `?x=[shortcode]`, doesn't run that shortcode, and the button's script has the encoded address.
- With a normal request the block shows the button with the page address, and the button's own script keeps its brackets.

**Protected comments and excerpts** (test-protected-comments-excerpts.php, from the 4.9.x information disclosure reports)
- A visitor doesn't see the comment text of a protected post through `get_comment_text()`, the comments feed (`comment_text_rss()`) or the comment excerpt (Latest Comments block).
- A visitor doesn't see the manual excerpt of a protected post through `get_the_excerpt()` or the REST API (`excerpt.rendered`).
- Comments and manual excerpts of unprotected posts are still shown; the auto excerpt of a protected post stays the protection message.

**Latest Posts block** (test-latest-posts-block.php, from the 2026-12 report on 4.9.4)
- A visitor doesn't see the content of a protected post in the core Latest Posts block, in full content mode or excerpt mode; an unprotected post in the same block is still shown.
- `post_password_required()` is unchanged after the block has rendered (the filter is only on while the block renders).

**Refunds** (test-refunds.php)
- A full refund marks the transaction Refunded; partial refunds add up to a full refund.
- A repeated notification isn't counted twice; a late partial notification doesn't undo a full refund.
- A refund without a transaction record saves nothing.
- The Stripe first payment refund passes the checkout txn ID; the PPCP first sale refund passes the order ID (not after a free trial, not when saved more than a day after the checkout).

**Stripe Buy Now: the amount check with tax** (test-stripe-payment-amount.php, from the 4.9.5 forum report about Stripe's automatic tax)
- Accepted: the price (no tax, or inclusive tax), the price plus the tax (exclusive tax), the same after a promo code, a full discount, and amounts in a zero-decimal currency.
- Rejected: less than the price, an amount between the price and the price plus the tax, more than the price when there is no tax.
- Only the comparison is tested. Reading the tax from the Stripe session and converting it from cents is not.

**Subscription records** (test-subscription-records.php)
- An agreement record with a translated status is found by its txn_type; an older one without a txn_type is found by its English status; renewal records aren't agreement records.
- PayPal Standard: the first payment isn't a recurring payment when the agreement status is translated; a later payment is.
- The payments list shows a translated agreement status with its color, and the other statuses.
- Deleting a payment record also deletes its payments table row.

**Payment member ID** (test-payment-member-id.php)
- The payments list's member profile link: a bad member ID is never printed; a member's link has their ID, also for a member found by the subscription ID.
- The payments list's status is escaped (also on an agreement record).
- `save_txn_record()`: a bad member ID from the custom field isn't saved (the record gets the subscription's member instead); a valid member ID is kept.
**Paid registration code** (test-paid-registration-code.php)
- A new paid member's registration code (the `code` of the paid registration link) can't be found from the payment time: the test tries md5(uniqid()) for every microsecond around the checkout, as in the 4.9.0 security report.
- The code is 32 lowercase hexadecimal characters (same format as before, so links and cookies keep working), and each new member gets a different one.
**Paid registration link** (test-paid-registration-link.php)
- A member created by the checkout is flagged; an existing member found by email or given by the swpm_id isn't.
- The registration code cookie finds its pending member; no cookie with a spoofed IP header finds nothing.
- The PayPal Standard token finds its pending member; a completed checkout doesn't hide a pending one from the same browser.

**Profile sync** (test-profile-sync.php)
- Names with apostrophes are saved without backslashes; email and password changes are synced.
- The sync doesn't run while the plugin updates the WP user; other member fields aren't changed.

**Registration level key** (test-registration-level-key.php)
- Activation creates a strong random key; an old uniqid() key is replaced when a registration form is shown.
- The form's level hash isn't an MD5 of the key and the level; a strong key is kept (forms already shown to visitors keep working).

**Role After Expiry** (test-role-after-expiry.php)
- The expiry role is applied and the level role restored; nothing changes for a level without the option.
- An administrator is never changed; admin account status changes apply and restore the roles.
- Activating a member that wasn't expired keeps its role.
- A role with admin powers (administrator, or a custom role with manage_options or promote_users) is not offered or saved as the expiry role, and one saved before is never given to the user (from the 4.9.2 report). A custom role without admin powers still works.

**Username check** (test-username-validation.php)
- A username with an asterisk is refused by the server's check too (the browser's check refuses it since 4.5.8); an empty name and other characters are refused.
- Letters, numbers and `. - _ @` are still accepted, and WordPress saves an accepted username unchanged (so the member record and the WP user keep the same username).
- A username longer than 60 characters is refused by the form (WordPress refuses such a login, and the member record would be left without a WP user); 60 characters are still accepted.

## Security scripts ([security/](security/))

| Script | Checks |
|---|---|
| auto-login-after-registration.php | Auto-login after registration authenticates on the server; no password in the redirect URL; email recovery instructions stay visible |
| email-activation.php | The activation and resend emails: token storage, no password emailed, the recipient, no early admin notification |
| forced-wp-login-sync.php | The login/logout sync between the member and the WP user session |
| paid-registration-completion.php | Completing a paid registration keeps the validated role and level and uses up the registration code; an old MD5 level hash is rejected before anything is saved |
| paid-registration-link-browser.php | The paid registration link shows only in the browser that paid (cookie or PayPal token), never by IP address |
| plugin-check-database-queries.php | Database queries use placeholders (member filters, meta keys, protection lookups, events, the expiry batch update) |
| recurring-payment-email.php | The recurring payment email: headers, the custom message filter, the merge tags |
| stripe-checkout-browser-token.php | The Stripe checkout browser token cookie: several checkouts, the token limit, invalid values |

---

## Not covered yet (ideas for new tests)

Payments
- PayPal Standard subscriptions: the paid registration link after a new buyer's signup, a real trial signup (the trial tests add the trial to a signup without one), a translated agreement status, partial refunds, eot. The signup, payment, refund and cancel fixtures are in [fixtures/paypal-ipn/](fixtures/paypal-ipn/); the others need captured IPNs.
- PayPal PPCP: the rest of the checkout (onApprove creating a new member; the subscription validation, the saved subscription amount for an existing member and the Buy Now capture are covered), the webhooks, refunds (with faked PayPal API answers).
- Stripe: the checkout session and the return to the site after the first payment (only the Buy Now amount comparison is covered); partial refunds over the webhook.
- Braintree.
- The checkout's swpm_id custom value comes from the browser. An invalid value is ignored (covered). A valid ID of another member is accepted, by design (see [known-issues/checkout-member-id.md](../known-issues/checkout-member-id.md)), so it has no test.

Members and access
- Registration with the default registration page and the "Enable Free Membership" setting; registration with email activation, and the emails it sends.
- Form Builder add-on registration forms (the add-on is in another repository, without these tests).
- Login and logout through the login forms (the failed login attempt limit and the IP address detection are covered by test-ip-address.php and test-login-limit-lockout.php).
- Password reset (link and generated password, the {password} merge tag).
- Content protection: posts, pages, categories, comments (only the visitor checks for comments and excerpts are covered), the more tag, partial protection.
- A logged-in member with the right level sees the comments and manual excerpts of a protected post.
- Membership expiry (the daily cron) and account renewal.

Admin
- Adding, editing and deleting members; the bulk actions; the CSV export.
- Membership level settings.
