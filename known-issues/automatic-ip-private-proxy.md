# Automatic IP detection trusts X-Forwarded-For from any private address

**Behavior:** With the "Visitor IP Address Source" setting on "Automatic" (the default), a request whose connection address (REMOTE_ADDR) is private or local (10/8, 172.16/12, 192.168/16, 127/8, ::1, fc00::/7) is treated as coming through the site's own proxy, and the last X-Forwarded-For address is used as the visitor's IP.

This has two side effects:
- If visitors connect directly over a private network (an intranet or local site), or the site's proxy passes the visitor's X-Forwarded-For through without adding its own entry, a visitor can choose the IP the plugin records. This affects the failed login attempt limit (off by default) and IP addresses that are only recorded (the event log, payment transactions, the member's last IP, active login sessions).
- If Cloudflare is in front of the site's own private load balancer, the last X-Forwarded-For address is a Cloudflare address, so visitors coming through the same Cloudflare server share one failed login counter. Since the lockout refuses every login (also with the correct password, added after 4.9.3), the visitors sharing that address can't log in until the lockout period is over (3 minutes by default). The same applies to any visitors who really share an IP address (an office network, a mobile carrier).

**Why we keep it:** Requiring the site owner to set a trusted proxy would make every visitor on a load-balanced site share the proxy's IP after upgrading, so a few failed logins could lock everyone out. Common proxies (Apache, Traefik, Caddy, and nginx configured to add the address) add or replace the visitor's IP, so the last entry can be trusted there. Before 4.9.3 any visitor on any site could choose their IP, so this is a much narrower case. Site owners can choose "Direct connection only" or a specific header, or use the `swpm_get_user_ip_address` filter.

**Where:** `SwpmUtils::get_user_ip_address()` and `SwpmUtils::is_private_ip_address()` in `simple-membership/classes/class.swpm-utils.php`.

**Raise it again if:** the plugin starts deciding something based on this IP besides the failed login limit (for example, access, member lookup or payment matching), or a common hosting setup is shown to pass the visitor's X-Forwarded-For through unchanged.
