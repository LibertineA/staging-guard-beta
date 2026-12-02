# Changelog

## `v1.0.0-beta` (Public Beta Evaluation Release)

- **Core Architecture:** Auto-deployed Must-Use drop-in (`mu-plugins/staging-guard-dropin.php`) with flat protected JSON config/rules in `uploads/staging-guard/`.
- **Environment & Kill-Switch:** `WP_ENVIRONMENT_TYPE`, scheme-agnostic URL identity fingerprinting, Clone Kill-Switch, and Production URL Fail-Safe.
- **Visual Badges:** High-contrast Admin Bar status pill with live blocked counters + optional dismissible frontend preview pill.
- **Hardened SMTP & Email Quarantine:** Priority `PHP_INT_MIN + 1` `pre_wp_mail` short-circuit, `phpmailer_init` safety net (stripping `Cc`/`Bcc` in redirect mode), HTTP Mailer API guard (SendGrid, Mailgun, Postmark, Brevo, Resend, SparkPost, SES), and sandboxed HTML/Raw Email Preview modal in Evidence Log.
- **Declarative API Firewall (`rules.json v1.2.0`):** 27+ rules across License Servers, AI APIs, Webhooks, Tracking, and E-Commerce/Invoicing/Shipping (`Szamlazz.hu`, `Billingo`, `Barion`, `SimplePay`, `Mollie`, `Klarna`, `Packeta`, `MyGLS`, `Foxpost`), Strict Whitelist mode, WooCommerce Webhook + Hookshot ping blocking.
- **Payment Sandbox & Cron Guard:** In-memory runtime `option_*` sandbox filters (Stripe, PayPal, PPCP, Barion, SimplePay, Mollie, WooCommerce Subscriptions) and Action Scheduler / `wp-cron.php` guard.
- **Database & Launch Tools:** Serialization- & Elementor JSON-safe Pre-Flight Scanner, Classic + WooCommerce HPOS GDPR Privacy Sanitizer, and 7-point Pre-Launch Checklist with Go-Live transition.
- **Agency Tooling:** Portable JSON Blueprint export/import, `wp staging-guard` WP-CLI suite, HMAC-SHA256 Hub connector, and full White-Label Branding (sidebar, plugins list, logo, brand colors).
