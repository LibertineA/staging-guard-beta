# WP Staging Guard (Agency Edition — Public Beta `v1.0.0-beta`)

> **Zero-Break Staging Environment Protection, Hardened SMTP Quarantine + HTML Email Preview, Declarative API Firewall, Payment Sandbox, WP-CLI, and Pre-Launch Audit Toolkit for WordPress & WooCommerce Agencies.**

Interactive Live Demo & Overview: **[https://staging-guard.21stcenturywebsites.hu/](https://staging-guard.21stcenturywebsites.hu/)**

---

## ⚠️ Important Beta Warnings

1. **Staging & Local Environments Only:** This `v1.0.0-beta` build is intended for **staging, development, and local testing environments**. Always take a full database and file backup before installing on a live site or running database tools.
2. **Always Dry-Run First:** Run **Dry Run Mode** before executing live mutations in the **Pre-Flight Scanner** or **GDPR Privacy Sanitizer**.
3. **Raw `curl_exec()` Disclaimer:** Standard WordPress HTTP (`wp_remote_*`) and email (`wp_mail` / `PHPMailer`) layers are intercepted automatically. Legacy third-party SDKs using raw `curl_exec()` or direct sockets outside WordPress APIs should still use sandbox keys or remain disabled in staging.
4. **Clean Uninstall:** Deactivating automatically removes `wp-content/mu-plugins/staging-guard-dropin.php`. Uninstalling deletes `/wp-content/uploads/staging-guard/` configuration, rules, and log files.

---

## Why Must-Use Architecture?

Standard WordPress plugins initialize too late. During activation, **WP Staging Guard** deploys a lightweight Must-Use drop-in (`wp-content/mu-plugins/staging-guard-dropin.php`) backed by flat, access-protected JSON files (`uploads/staging-guard/config.json` and `rules.json`). Protections fire **before** themes, WooCommerce, SMTP plugins, or license checks load.

---

## Key Features Unlocked in Beta

- **Environment Identity & Clone Kill-Switch:** Evaluates `WP_ENVIRONMENT_TYPE` and normalized URL fingerprints (scheme-agnostic, subdirectory-aware). Cloned sites are locked down automatically; sites matching your registered `Production Site URL` bypass shields in `Auto` mode to prevent accidental `noindex`.
- **Visual Admin Bar & Optional Frontend Staging Badges:** High-contrast WP Admin Bar pill displaying live blocked totals and Cron Guard state (adapts automatically to White-Label branding), plus an optional dismissible bottom-right pill on frontend previews.
- **Hardened SMTP & Email Quarantine + Built-in HTML Preview:**
  - Short-circuits `pre_wp_mail` at `PHP_INT_MIN + 1` (defeating FluentSMTP, WP Mail SMTP, Easy WP SMTP, and PHPMailer cleanly).
  - Attaches a priority `999999` `phpmailer_init` safety net (stripping `Cc`/`Bcc` in `Redirect` mode).
  - Blocks direct transactional mailer HTTP APIs (`SendGrid`, `Mailgun`, `Postmark`, `Brevo`, `Resend`, `SparkPost`, AWS SES) in discard modes.
  - Stores the latest 50 intercepted emails for safe inspection inside WP Admin using a sandboxed `<iframe sandbox="">` HTML & Raw preview modal.
- **Declarative API Firewall (`rules.json v1.2.0` — 27+ Rules):**
  - Mocks `200 OK` schema-valid JSON responses across **License Servers** (Elementor Pro, Freemius, ACF Pro, WP Rocket, UpdraftPlus, Wordfence, WPMU DEV), **AI APIs** (OpenAI, Anthropic Claude), **Webhooks** (Slack, Zapier, Make.com + WooCommerce `woocommerce_webhook_should_deliver` & Hookshot save/ping HTTP calls), **Tracking** (GA MP, HubSpot, Mailchimp), and **E-Commerce / Invoicing / Shipping** (`Mollie`, `Klarna`, `Barion`, `SimplePay`, `Szamlazz.hu`, `Billingo`, `Packeta`, `MyGLS`, `Foxpost`).
  - Supports **Strict Whitelist Mode** (`wordpress.org`, loopback host, and explicit allowed domains only).
- **In-Memory Payment Gateway Sandbox:** Forces WooCommerce Stripe, PayPal Standard, PPCP, Barion, SimplePay, Mollie, and WooCommerce Subscriptions (`is_duplicate_site`) into Test/Sandbox mode via runtime `option_*` filters without mutating stored database options.
- **Cron & Action Scheduler Guard:** Pauses WooCommerce Action Scheduler background queues (`action_scheduler_queue_runner_concurrent_batches = 0`), suppresses loopback `wp-cron.php` spawns, and halts direct `DOING_CRON` bursts while staging protections are active.
- **Serialization- & Elementor-Safe Pre-Flight Scanner:** Cursor-paginated (`last_id`) search & replace across `wp_options` (excluding transients), `wp_posts` (strictly excluding `guid` and revisions), and `wp_postmeta` — preserves nested PHP serialization and handles Elementor/Gutenberg JSON-escaped slashes (`https:\/\/...`).
- **GDPR Privacy Sanitizer (Classic + WooCommerce HPOS):** Anonymizes non-admin users, classic `wp_postmeta` and HPOS (`wc_orders` / `wc_order_addresses`) orders, and comments with RFC 2606 `@sanitized.invalid` placeholders, protected by a typed `SANITIZE` gate and a `403` Production Lockout.
- **7-Point Pre-Launch Checklist & One-Click Go-Live:** Audits protection state, `blog_public`, admin emails, gateway test modes, SSL, `WP_DEBUG_DISPLAY`, and domain alignment.
- **Agency JSON Blueprints, White-Labeling & Hub Connector:** Portable blueprint export/import (stripping site URLs and Hub secrets), full branding (`wp-admin/plugins.php` row, sidebar, logo, palette with contrast calculation), and HMAC-SHA256 Hub heartbeat telemetry.

---

## Requirements & Installation

- **WordPress:** `5.8+`
- **PHP:** `7.4+`

### Option A: Install Beta ZIP (Recommended)
1. Download `staging-guard-beta.zip` from **[GitHub Releases](https://github.com/LibertineA/staging-guard-beta/releases)** (or from **[staging-guard.21stcenturywebsites.hu](https://staging-guard.21stcenturywebsites.hu/)**).
2. In your **staging/local** WordPress Admin, go to **Plugins -> Add New Plugin -> Upload Plugin**, upload the ZIP, and activate it.
3. Open **Staging Guard** in the Admin sidebar.

### Option B: Install via Git Clone (for Testing in `wp-content/plugins/`)
```bash
cd wp-content/plugins
git clone https://github.com/LibertineA/staging-guard-beta.git staging-guard
wp plugin activate staging-guard
```

---

## WP-CLI Commands

```bash
# View current environment evaluation, shields, and blocked counts
wp staging-guard status
wp staging-guard status --format=json

# Force staging shield on or off
wp staging-guard shield enable
wp staging-guard shield disable

# Export or import portable agency blueprints
wp staging-guard export agency-blueprint.json
wp staging-guard import agency-blueprint.json

# View or clear intercepted events
wp staging-guard logs --limit=20
wp staging-guard logs --clear

# Run the 7-point pre-launch readiness audit
wp staging-guard checklist

# Simulate or execute GDPR anonymization across all batches (Classic + Woo HPOS)
wp staging-guard sanitize --dry-run
wp staging-guard sanitize --yes

# Switch cleanly to Production Mode
wp staging-guard go-live --yes
```

---

## What We Need Feedback On (Beta Focus)

If you test this beta on a cloned staging site or WooCommerce store, please open an issue using our templates:
1. **Missing Rules / Gateways:** Which license servers, SMTP API plugins, payment gateways, or shipping/invoicing integrations are missing from `rules.json`?
2. **Real-World Host Compatibility:** Did `staging-guard-dropin.php` deploy cleanly on your host (shared hosting, Bedrock, GridPane, SpinupWP, Nginx, LocalWP, WAMP)? Any permission/MU-plugin quirks?
3. **Cron & Action Scheduler Behavior:** Would you prefer selective hook pausing in addition to the full Action Scheduler queue pause?

### Founding Tester Perks
Active beta testers who submit reproducible bug reports, missing vendor API rules, or concrete UX/workflow feedback will receive **Founding Tester perks** (**50% lifetime discount** or **1 year free Pro license**) when the commercial Pro/Agency release launches.

👉 **[Report a Bug or Request an API Rule](https://github.com/LibertineA/staging-guard-beta/issues/new/choose)**
