# Yoctobe Shield

Stops bots and spam on a WordPress site with Cloudflare Turnstile, without putting a captcha on any form.

- **One check per visitor, not one per form.** The first time a visitor starts using a form, Turnstile runs in the background (no puzzle; at most a tick box when Cloudflare is unsure). The site confirms the result with Cloudflare and gives the browser a signed cookie, the pass, good for 12 hours or 30 submissions. After that the browser gets a new one by itself, so one solved check cannot feed a bot for long.
- **Everything that receives input asks for the pass.** Login, registration, password reset, comments, forms, checkout. A request without one is refused before the password is looked up or the form plugin runs. Checking a pass is one cookie and one signature: no call to Cloudflare, and a bot without one is turned away without touching the database.
- **Readers cost nothing.** Nothing is loaded from Cloudflare until someone touches a form. Pages are identical for every visitor, so page caches (LiteSpeed Cache, WP Super Cache, WP Fastest Cache, Cloudflare) keep working. The script is 1.7 KB compressed.
- **A form sent too early waits.** If someone clicks Log in or Send before the pass has arrived, the form is held for that second and then sent by itself.
- **It cannot lock you out with wrong keys.** Protection starts only after Cloudflare has accepted both keys in a real check from the settings page.

## What is protected

| | |
|---|---|
| WordPress | login, registration, password reset, comments |
| WooCommerce | login, registration, password reset, reviews, checkout (classic, block and express buttons) |
| Forms | Contact Form 7, Ninja Forms, MetForm, Jetpack forms, Mailchimp for WordPress, WP Job Openings (HireZoot), Site Reviews, Strong Testimonials, ThemeREX Addons, WPForms, Fluent Forms, Forminator, Gravity Forms, Elementor Pro forms |
| Other | AI Engine chatbot messages and uploads |
| XML-RPC | passwords are refused through `xmlrpc.php`, and pingbacks and trackbacks are closed. Jetpack and the WordPress.com apps keep working: they sign their requests instead of sending a password. |

Not checked: people logged in who can write posts, the REST API with an application password, WP-CLI and cron.

## Setup

1. In the Cloudflare dashboard open **Turnstile** and add a widget: mode **Managed**, and the site's domain among its hostnames. One widget takes up to 10 domains (subdomains are included), so one pair of keys can serve all your sites.
2. On the site, open **Settings > Shield**, paste the site key and the secret key, and save.
3. The page checks the keys with Cloudflare by itself and shows **Protection is on**. If a key is wrong or the domain is missing from the widget, it says which.

The keys can also be set in `wp-config.php`:

```php
define( 'YSH_SITEKEY', '0x4AAA...' );
define( 'YSH_SECRET', '0x4AAA...' );
```

**Check a visitor** has two settings. *When they start using a form* is the default and the lightest. *As soon as they move, scroll, tap or type* is for shops with express payment buttons (Apple Pay, Google Pay), which sit in a frame and tell the page nothing when clicked. Login, cart, checkout and account pages are always checked as soon as they open.

## A form that is not covered

Add one line under **More forms**:

```
ajax:my_form_action        the admin-ajax action the form sends
post:my_field_name         a field the form always sends
rest:/my-plugin/v1/submit  the start of its REST route (POST only)
```

Or in code, with the `ysh_rules` filter. Other filters: `ysh_pass_ttl` (seconds a pass lasts), `ysh_pass_uses` (submissions per pass) and `ysh_text` (the three messages visitors can see, in English and French).

## Locked out?

Add `define( 'YSH_OFF', true );` to `wp-config.php`, or deactivate the plugin from WordPress.com (Jetpack). If Cloudflare cannot be reached, or the secret key is revoked later, visitors are let through and the settings page says so.

## Cookies

`ysh_pass` (the pass, not readable by scripts) and `ysh_ok` (tells the page a pass exists). Both last 12 hours, hold no personal data and exist only to keep bots out. Turnstile itself is covered by [Cloudflare's Turnstile privacy addendum](https://www.cloudflare.com/turnstile-privacy-policy/).

## Releasing

Sites check `main` once an hour and install a higher version by themselves. **Whatever is on `main` goes live.**

1. Change `assets/shield.js`, then rebuild: `npx terser assets/shield.js -c -m -o assets/shield.min.js`.
2. Raise the version in `yoctobe-shield.php`, in both places.
3. Push to `main`. To skip the wait, open `/wp-json/ysh/v1/update` on a site.

## Licence

GPLv2 or later.
