# A membership level can have the Administrator role, and a payment for it gives that role

Decided: 2026-11-14 (confirmed again 2026-12-10, after an outside report). Area: membership levels, payments, WordPress roles.

## Behavior

A membership level's "Default WordPress Role" can be Administrator (or another role with admin powers). If the site owner also creates a payment button for that level:

- An existing member who pays for it (a level upgrade by payment) gets that role. The payment handlers apply the level's role with no admin-role check.
- A new buyer can't finish registering: front-end registration refuses a level whose role is Administrator. The site owner can create that member from the admin dashboard.

Users who are already administrators are never changed by the plugin.

## Why we keep it

- It is a site owner's choice. Some site owners do sell or grant administrator access through a level.
- Only a site administrator (manage_options) can give a level a role with admin powers, or create a payment button for such a level, even when the plugin's dashboard is opened to other users (fixed in 4.9.1).
- It needs a real, verified payment of the button's full price. Forged payment notices are rejected, and the amount, currency and subscription terms are checked.

## Where

- `SwpmMemberUtils::update_wp_user_role()` and `update_wp_user_role_with_level_id()` in `simple-membership/classes/class.swpm-utils-member.php`: apply the level's role; skip users who are already administrators.
- `SwpmLevelForm::role()` in `simple-membership/classes/class.swpm-level-form.php` and the payment button views (`views/payments/admin_create_payment_buttons.php`, `admin_edit_payment_buttons.php`): only a site administrator can use an admin-powered role or level.
- `prepare_and_create_wp_user_front_end()` in `simple-membership/classes/class.swpm-front-registration.php`: refuses the Administrator role for front-end registration.
- The "WordPress Role After Expiry" option never offers or applies a role with admin powers (that is a different feature, see `get_roles_for_role_after_expiry()`).
- Tests: the "Admin roles: delegated managers" endpoint tests (see `tests/TESTS.md`).

## Raise it again if

- Someone other than a site administrator can give a level an admin-powered role, create a payment button for such a level, or move a member into it.
- A member can get such a level without a real payment of its full price (for example, by changing the button or level in the payment request).
- The site owner decides to block (or allow) both paths the same way: the payment upgrade and front-end registration currently behave differently.
