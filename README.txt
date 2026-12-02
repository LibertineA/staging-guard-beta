=== WP Staging Guard (Agency Edition — Beta Preview) ===
Contributors: 21stcenturywebsites
Tags: staging, development, email quarantine, firewall, woocommerce, search replace, gdpr, wp-cli
Requires at least: 5.8
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0-beta
License: Proprietary Beta Evaluation License

Zero-break staging environment protection, declarative API firewall, SMTP email quarantine with HTML preview, payment sandbox enforcer, WP-CLI, and pre-launch toolkit for WordPress agencies.

== Description ==

WP Staging Guard prevents staging and local WordPress clones from causing real-world production incidents (accidental customer emails, search engine indexing, live payment charges, invoicing/ERP triggers, WooCommerce webhooks, or OpenAI/Anthropic token drain).

Unlike standard plugins, Staging Guard deploys an early-execution Must-Use drop-in (`wp-content/mu-plugins/staging-guard-dropin.php`) so protections fire before third-party plugins initialize.

= Features Included in This Beta =
* **Environment Identity & Clone Kill-Switch:** Integrates with `WP_ENVIRONMENT_TYPE` and compares normalized site URLs to automatically lock down cloned sites and bypass protections when running on your registered Production URL.
* **Admin Bar & Optional Frontend Staging Badges:** Displays a high-contrast color-coded Admin Bar status pill with live blocked counters (respecting White-Label branding) plus an optional dismissible frontend indicator for client previews.
* **SEO Shield:** Enforces `X-Robots-Tag: noindex, nofollow` globally via HTTP headers and a late `template_redirect` override.
* **Hardened SMTP & Email Quarantine:** Short-circuits `pre_wp_mail` at `PHP_INT_MIN + 1` (stopping FluentSMTP, WP Mail SMTP, and PHPMailer cleanly), adds a `phpmailer_init` safety net (stripping `Cc`/`Bcc` in Redirect mode), and blocks transactional HTTP mailer APIs (`SendGrid`, `Mailgun`, `Postmark`, `Brevo`, `Resend`, `SparkPost`, AWS SES) in discard modes.
* **Evidence Log & Built-In HTML Email Preview:** Stores the latest 200 blocked events with `debug_backtrace()` caller attribution plus a sandboxed (`<iframe sandbox="">`) HTML & Raw source preview modal for the latest 50 intercepted emails.
* **Declarative API Firewall & E-Commerce Shield (`rules.json v1.2.0`):** Blocks/mocks 200 OK JSON responses for **27+ vendor rules** across License Servers, AI APIs (OpenAI, Anthropic), Webhooks (Slack, Zapier, Make, WooCommerce Webhooks + Hookshot save/ping calls), Tracking, and **E-Commerce / Invoicing / Shipping** (`Szamlazz.hu`, `Billingo`, `Barion`, `SimplePay`, `Mollie`, `Klarna`, `Packeta`, `MyGLS`, `Foxpost`), plus an optional Strict Whitelist Mode.
* **Expanded Payment Gateway Sandbox Enforcer:** Forces WooCommerce Stripe, PayPal, PPCP, Barion, SimplePay, Mollie, and WooCommerce Subscriptions duplicate-site mode in memory without modifying database options.
* **Cron & Action Scheduler Guard:** Pauses WooCommerce Action Scheduler background queues, suppresses loopback `wp-cron.php` spawns, and halts direct `DOING_CRON` bursts while staging protection is active.
* **Pre-Flight Database Scanner:** Serialization-aware and Elementor JSON-escaped (`https:\/\/...`) cursor-paginated search & replace across `wp_options`, `wp_posts` (strictly excluding `guid`), and `wp_postmeta`.
* **Pre-Launch Checklist:** 7-point launch readiness audit with one-click Production Mode transition.
* **GDPR Privacy Sanitizer:** Cursor-paginated anonymization of non-admin users, WooCommerce order meta (both classic `wp_postmeta` and HPOS `wc_orders` / `wc_order_addresses`), and comment author PII (strictly locked to active staging environments).
* **Agency Configuration Blueprints & WP-CLI:** Export/import portable JSON blueprints (auto-stripping site URLs and Hub secrets) and automate workflows via `wp staging-guard` (`status`, `shield`, `export`, `import`, `logs`, `checklist`, `sanitize`, `go-live`).
* **Agency Hub Connector & Full White-Label Branding:** HMAC-SHA256 signed Heartbeat telemetry plus full White-Label branding across the sidebar, `wp-admin/plugins.php` plugin row, Media Library logo, and custom header/accent colors.

== IMPORTANT BETA WARNINGS ==

1. **STAGING & LOCAL ENVIRONMENTS ONLY:** This is a pre-release Beta evaluation build. Do NOT install directly on a live production website without taking a full database and file backup first.
2. **DESTRUCTIVE DATABASE TOOLS:** Always run **Dry Run (Audit / Preview Mode)** before executing live mutations in the **Pre-Flight Scanner** or **GDPR Sanitizer**, and take a full database backup beforehand.
3. **RAW CURL DISCLAIMER:** Plugins using standard WordPress APIs (`wp_mail`, `PHPMailer`, `wp_remote_*`) are intercepted automatically; third-party SDKs performing raw `curl_exec` or direct socket calls should still have sandbox credentials configured or be deactivated on staging.
4. **CLEAN UNINSTALL:** Deactivating the plugin automatically removes `wp-content/mu-plugins/staging-guard-dropin.php`. Deleting the plugin removes `/wp-content/uploads/staging-guard/` configuration and log files.

== Installation ==

1. In your staging/local WordPress Admin, navigate to **Plugins -> Add New Plugin -> Upload Plugin**.
2. Upload `staging-guard-beta.zip` and click **Install Now**, then **Activate Plugin**.
3. Open **Staging Guard** in the WordPress Admin sidebar to configure and test all modules.

== Beta Feedback & Founding Tester Perks ==

Please report bugs, edge cases, or missing vendor API rules from your staging tests! Active beta testers who provide actionable feedback will receive Founding Tester perks when the commercial Pro & Agency editions launch.
