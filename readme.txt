=== Zoho Payments for WooCommerce ===
Contributors: zohopayments
Tags: woocommerce, zoho payments, payment gateway, upi, zoho pay
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Accept Cards, UPI, Net Banking, Wallets (India) and Cards & ACH (US) in WooCommerce via Zoho Payments with on-demand OAuth token caching.

== Description ==

**Zoho Payments for WooCommerce** connects your WooCommerce store to Zoho Payments with full support for both the **India (`zoho.in`)** and **United States (`zoho.com`)** editions.

Built with a lightweight, production-grade architecture, the plugin supports both **Classic Checkout** and **WooCommerce Cart & Checkout Blocks**, as well as **High-Performance Order Storage (HPOS)**.

= Key Features =

* **Dual-Edition Support:** Switch seamlessly between **India (`zoho.in`)** and **United States (`zoho.com`)** accounts with dedicated Live and Sandbox environments.
* **On-Demand OAuth 2.0 Token Caching:** Zero background cron jobs. Access tokens are generated only when an API action occurs, cached in WordPress transients with mutex locking, and reused until expiry.
* **Embedded Zoho Checkout Widget:** Customers complete payments securely via Zoho's official embedded checkout modal without leaving your store.
* **WooCommerce Blocks & HPOS Ready:** Native integration with the WooCommerce Checkout Block and Custom Order Tables.
* **Refunds from WooCommerce Admin:** Initiate full or partial refunds directly from WooCommerce order screens with idempotent lock protection.
* **Secure Webhook Verification:** Verifies `X-Zoho-Webhook-Signature` HMAC-SHA256 signatures and timestamps, deduplicates events, and safely ignores non-WooCommerce events when sharing a Zoho account across platforms.
* **Clean Uninstallation:** Removes plugin settings, OAuth credentials, and transients on uninstall while preserving all WooCommerce order history.

= External Services =

This plugin connects to external Zoho Payments services to authenticate your merchant account, initialize checkout sessions, verify transactions, and process refunds:

* **Zoho Accounts OAuth 2.0 (`https://accounts.zoho.in` and `https://accounts.zoho.com`)**
  * Used when the store administrator connects OAuth and whenever the plugin refreshes an expired OAuth access token on demand.
  * Data sent: OAuth Client ID, Client Secret, authorization code or refresh token, and redirect URI.
* **Zoho Payments REST API (`https://payments.zoho.in`, `https://paymentssandbox.zoho.in`, `https://payments.zoho.com`, `https://paymentssandbox.zoho.com`)**
  * Used during checkout, payment verification, webhook validation, and merchant-initiated refunds.
  * Data sent: Zoho Account ID, order total, currency, order ID reference, and refund details.
* **Zoho Payments Checkout Widget SDK (`https://static.zohocdn.com/zpay/zpay-js/v1/zpayments.js`)**
  * Loaded on the WooCommerce order-pay page to render Zoho's PCI-compliant embedded payment widget.
  * Data sent: Payment session ID, amount, currency, and customer billing name, email, and phone number (for checkout prefill).
* **Zoho Legal Policies:**
  * Terms of Service: [https://www.zoho.com/terms.html](https://www.zoho.com/terms.html)
  * Privacy Policy: [https://www.zoho.com/privacy.html](https://www.zoho.com/privacy.html)

= Source Code =

The full source code and readable, unminified source files for all bundled minified assets (`assets/admin.css`, `assets/admin.js`, `assets/blocks.js`, and `assets/checkout.js`) are included directly in this plugin alongside the minified runtime files (`*.min.css`, `*.min.js`) and maintained publicly on GitHub:

* GitHub Repository: [https://github.com/vistavisuals/zohopayments-for-woocommerce](https://github.com/vistavisuals/zohopayments-for-woocommerce)


== Installation ==

1. Upload the `zoho-payments-for-woocommerce` folder to `/wp-content/plugins/` or install the ZIP file via **Plugins → Add New → Upload Plugin**.
2. Activate the plugin through the **Plugins** menu in WordPress (requires WooCommerce 7.0+).
3. Go to **WooCommerce → Settings → Payments → Zoho Payments**.
4. Choose your **Edition** (`India` or `United States`) and toggle **Enable Sandbox** if testing.
5. Create an ORG Client in the Zoho API Console (`https://api-console.zoho.com/add?client_type=ORG`) and paste the **Authorized Redirect URI** shown in the plugin settings.
6. Enter your **Account ID**, **API Key**, **OAuth Client ID**, and **OAuth Client Secret**, then click **Save changes**.
7. Click **Connect Zoho OAuth** to authorize your store.
8. Copy the **Webhook URL** into **Zoho Payments → Developer Space → Webhooks**, subscribe to `payment.succeeded`, `payment.failed`, `refund.succeeded`, and `refund.failed`, and save your **Webhook Signing Key** in WooCommerce settings.

== Frequently Asked Questions ==

= Does this plugin support WooCommerce Cart and Checkout Blocks? =

Yes. It declares native compatibility with both WooCommerce Cart & Checkout Blocks and High-Performance Order Storage (HPOS).

= Does it run hourly cron jobs to refresh OAuth tokens? =

No. Tokens are generated strictly on demand when a payment, verification, or refund request occurs, and cached securely until expiry.

= Which currencies are supported? =

India (`zoho.in`) accounts support `INR`. United States (`zoho.com`) accounts support `USD` and other currencies enabled on your Zoho Payments account.

= Will uninstalling the plugin delete my WooCommerce orders? =

No. Uninstalling removes only Zoho Payments settings, OAuth tokens, and plugin transients. All WooCommerce orders and transaction records remain untouched.

== Changelog ==

= 1.0 =
* Initial release with India (`zoho.in`) and US (`zoho.com`) dual-edition support.
* On-demand OAuth 2.0 token caching with mutex locking and automatic 401 retry.
* Embedded Zoho Payments checkout widget for Classic and Block Checkout.
* WooCommerce HPOS compatibility, admin refunds, and HMAC-SHA256 webhook verification.

== Upgrade Notice ==

= 1.0 =
Initial production release of Zoho Payments for WooCommerce.
