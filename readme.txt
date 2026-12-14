=== Info y Más Mailer ===
Contributors: infoymas
Tags: smtp, gmail, email log, wp mail, mcp
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 3.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send WordPress emails through SMTP or the Gmail API (OAuth 2.0), with a test tool, an email log, alerts and MCP tools for AI assistants.

== Description ==

WordPress sends email with the PHP `mail()` function by default, and many hosts either block it or send it straight to spam. **Info y Más Mailer** routes every email sent through `wp_mail()` through a real mailbox.

Nothing changes until you choose a sending method: WordPress keeps sending your emails as before. Once configured, the plugin offers:

* **Standard SMTP** — IONOS, OVH, Hostinger, Office 365 SMTP, your own server… Works with TLS (587) or SSL (465), and the password is stored encrypted (or defined in `wp-config.php`).
* **Gmail, the simple way** — a preset that fills in Google's SMTP settings; you only need your Gmail address and a Google app password (no Google Cloud project).
* **Gmail / Google Workspace through the Gmail API** (advanced) — secure OAuth 2.0 sign-in with your own Google Cloud app, no password stored on the site. It only asks for permission to send email (`gmail.send`) and to see the address of the connected account; it cannot read your mail and works over HTTPS, so it keeps working even when your host blocks SMTP ports.

= Features =

* **Test email with diagnostics**: send a test through each connection and see the SMTP dialogue (credentials hidden) or the Gmail API answer, with tips for the most common errors.
* **Email log**: date, status, recipients, CC/BCC, sender, subject, headers, the plugin that sent the email, every attempt with its error and, optionally, the content. Filters by status, text and dates. Automatic cleanup after the number of days you choose.
* **Email alerts** when an email fails, grouped so your inbox is not flooded.
* **Dashboard widget** with the status of each connection and the figures of the last 7 days.
* **Force the sender** so every email leaves from a mailbox your provider accepts.
* **Import from another SMTP plugin** in one click: WP Mail SMTP, FluentSMTP, Easy WP SMTP, Post SMTP, GoSMTP and SMTP Mailer (method, sender and SMTP details, including the password when it can be read). From WP Mail SMTP, FluentSMTP and Post SMTP, the Gmail OAuth client is imported too, with the existing connection when possible: send a test and, if it fails, connect with Google again. Only the main connection is imported, and sending methods this plugin does not have (other email APIs) are not.
* **Constants in `wp-config.php`**: any setting can be locked with an `IYM_MAILER_<KEY>` constant.
* **Compatible** with the standard WordPress filters (`wp_mail_from`, `wp_mail_from_name`, `wp_mail_content_type`, `wp_mail_charset`, `phpmailer_init`), WooCommerce, contact forms and any plugin that uses `wp_mail()`.
* **Translation ready**.

= MCP tools for AI assistants =

On WordPress 6.9+ the plugin registers abilities through the core **Abilities API**. With the official [MCP Adapter](https://github.com/WordPress/mcp-adapter) plugin they become MCP tools that Claude, n8n or any MCP client can use with an administrator account:

* `iym-mailer/get-status` — connections, sender, last 7 days and recent failures.
* `iym-mailer/get-settings` — settings (passwords and tokens are never returned).
* `iym-mailer/list-logs` and `iym-mailer/get-log` — search the log and read an email. When asked to, `get-log` also returns the saved email body to the administrator (it may contain personal data or access links).
* `iym-mailer/get-stats` — totals, success rate, breakdown by method, source and day, top errors.

= Info y Más Mailer Pro =

A separate add-on (not required) adds a backup connection (SMTP ↔ Gmail), automatic retries, resend and CSV export from the log, attachment copies, webhook alerts (n8n…), a weekly summary, a statistics tab with charts, email history import from WP Mail SMTP Pro, FluentSMTP and Post SMTP and MCP tools that send or change settings. The free plugin is fully functional on its own. [Learn more about Pro](https://infoymas.es/info-y-mas-mailer-pro/).

== External services ==

This plugin connects to Google services **only if you use Gmail**, either with an app password over SMTP or with the Gmail API (OAuth 2.0). With SMTP through another provider, the plugin sends nothing to Google, unless a Google account is still connected and you test the Gmail connection or disconnect it.

**Gmail with an app password** ("Gmail (simple: app password)", or SMTP with the server `smtp.gmail.com`): every time WordPress sends an email through this connection, the plugin connects to Google's SMTP server `smtp.gmail.com` and sends your Gmail address, the app password and the full email (sender, recipients, subject, content, attachments) so Google can deliver it.

**Gmail API with OAuth 2.0** (only if you choose the "Gmail / Google Workspace" sending method, or set it as a connection, and connect a Google account):

* **Google OAuth 2.0** (`accounts.google.com`, `oauth2.googleapis.com`, `www.googleapis.com/oauth2/v3/userinfo`): used when you click "Connect with Google" and whenever a new access token is needed. It sends your OAuth Client ID and Client Secret, the authorization code or refresh token and the redirect URI of your site; it receives access tokens and the email address of the connected account.
* **Gmail API** (`gmail.googleapis.com`): used every time WordPress sends an email with the Gmail method. It sends the full email (recipients, subject, content, attachments) so Google can deliver it.
* When you click "Disconnect", the refresh token is revoked at `oauth2.googleapis.com/revoke`.

Google's terms: [Google APIs Terms of Service](https://developers.google.com/terms) · [Google Privacy Policy](https://policies.google.com/privacy).

If you use SMTP, the plugin connects to the SMTP server you configure (for example your hosting provider) to deliver your emails; check that provider's terms and privacy policy.

The plugin does not send any data to Info y Más and contains no tracking.

== Installation ==

1. Install and activate the plugin from **Plugins → Add New**, or upload the `info-y-mas-mailer` folder to `/wp-content/plugins/`.
2. Go to **Settings → Info y Más Mailer**.
3. Choose **Standard SMTP** and fill in the server, port, encryption, username and password given by your email provider (IONOS Spain: `smtp.ionos.es`, port 587 with TLS), or choose one of the **Gmail** options and follow the steps below.
4. Set the sender email and name, save, and send a test from the **Test email** tab.

= Gmail, the simple way (app password) =

1. Turn on 2-Step Verification on your Google account.
2. Create an app password at [myaccount.google.com/apppasswords](https://myaccount.google.com/apppasswords).
3. Choose **Gmail (simple: app password)**, enter your full Gmail address as Username and as From email, and the 16-character code as Password (if you leave it empty, the previously saved password is kept).
4. Save and send a test from the **Test email** tab.

Google Workspace administrators may block app passwords. An app password gives broader access to your account than the send-only OAuth permission; you can revoke it at any time in your Google account.

= Gmail / Google Workspace (advanced: API with OAuth 2.0) =

Choose **Gmail / Google Workspace (advanced: API with OAuth 2.0)**: a step-by-step assistant in the plugin settings links to the Google Cloud pages.

1. In [Google Cloud Console](https://console.cloud.google.com/projectcreate), create a project and enable the **Gmail API** (check that the right project is selected).
2. Configure the OAuth consent screen ("Internal" for your own Google Workspace organization, or "External" and then **In production**: in "Testing" mode Google expires the token after 7 days). With "External" and an unverified app, Google may show a warning when you connect.
3. Create an OAuth client of type **Web application** and add the redirect URI shown in the plugin settings (there is a **Copy** button) to "Authorized redirect URIs".
4. Download the client's JSON file as soon as you create it (the secret may not be shown again) and import it in the plugin, or paste the Client ID and Client Secret by hand. The file is read in your browser and is not uploaded. It contains the secret: afterwards, delete it or keep it in a safe place.
5. Save the changes and click **Connect with Google**.

== Frequently Asked Questions ==

= Do I need a Google Cloud account to use Gmail? =

Not with the simple method: an app password is enough (it requires 2-Step Verification, and Google Workspace administrators may block it). You need one only for the advanced Gmail API method, where you create your own OAuth app. With both methods your emails go directly to Google, without any server of ours, and the plugin does not depend on any external account of ours.

= Which emails are affected? =

Every email sent through `wp_mail()`: WordPress notifications, WooCommerce, contact forms, newsletters that use `wp_mail()`, etc.

= Is the email content stored? =

Only if the "Save the email body" option is on (it is by default, so you can read the emails in the log). The content may include personal data or password reset links; entries are deleted after the number of days you set (30 by default). You can turn content storage, or the whole log, off.

= Can I keep the password out of the database? =

Yes: add `define( 'IYM_MAILER_SMTP_PASS', 'your-password' );` to `wp-config.php`. Any other setting can be locked the same way (`IYM_MAILER_SMTP_HOST`, `IYM_MAILER_SMTP_USER`…).

= Can I use it together with another SMTP plugin? =

Not at the same time: two SMTP plugins can cause duplicate or failed emails. Import the settings from WP Mail SMTP, FluentSMTP, Easy WP SMTP, Post SMTP, GoSMTP or SMTP Mailer (Tools tab), send a test and then deactivate the other plugin.

= I used an earlier copy installed in the `iym-mailer` folder. How do I switch? =

Deactivate the old plugin, then remove its `iym-mailer` folder by FTP or your host's file manager. **Never click "Delete" on it**: that erases your settings and email log, which this version reuses. If you use the Pro add-on, switch the free plugin first, then update Pro to 1.2.2. SMTP sites configured only with `wp-config.php` constants must also define `IYM_MAILER_SMTP_HOST`.

= Why does Gmail show a different sender? =

Gmail always sends from the connected account, unless the sender email you set is a verified "Send mail as" alias of that account.

== Screenshots ==

1. Settings: sending method, SMTP and Gmail connection.
2. Test email with SMTP diagnostics.
3. Email log with filters.
4. Detail of a logged email.
5. Dashboard widget.

== Changelog ==

= 3.1.0 =
* No connection is preset: WordPress keeps sending until you choose a sending method. The HTML preview in the log no longer loads remote content.
* New simple Gmail setup with an app password (SMTP preset).
* Step-by-step assistant for the advanced Gmail setup, with a button to copy the redirect URI and import of the OAuth client JSON file (read in the browser, not uploaded).
* Scripts and styles are now loaded as files (no more inline scripts or style blocks).
* Longer, unique prefix for all PHP classes.
* The Gmail access token is stored encrypted.
* Uninstall cleans every site of a multisite network.
* Statistics reject invalid date ranges.
* Settings import from FluentSMTP, Easy WP SMTP, Post SMTP, GoSMTP and SMTP Mailer, in addition to WP Mail SMTP.
* Importing settings never keeps a previous SMTP password for a new server, or a previous Google secret or token for another OAuth client.

= 3.0.1 =
* All texts in English with the Spanish (es_ES) translation bundled.
* WordPress.org Plugin Check fixes (prepared queries, WP_Filesystem).
* Requires WordPress 6.2, tested up to 7.1.

= 3.0.0 =
* Split into a free plugin and an optional Pro add-on.
* Code and texts in English, Spanish translation included.
* Extension hooks for add-ons.

= 2.1.0 =
* Dashboard widget with connection status.
* WP Mail SMTP history import (now in Pro).

= 2.0.0 =
* Full email log, alerts, WP Mail SMTP settings import and MCP abilities.

= 1.0.0 =
* First version: SMTP and Gmail API (OAuth 2.0), test email and basic log.

== Upgrade Notice ==

= 3.1.0 =
From iym-mailer/: deactivate it and remove its folder by FTP, never "Delete" (erases settings and log). Switch before updating Pro to 1.2.2. SMTP set up only by constants? Also define IYM_MAILER_SMTP_HOST.

= 3.0.1 =
Translation and code-quality update. No settings change.

= 3.0.0 =
The backup connection, retries, resend, export, webhook alerts, weekly summary and charts move to the optional Pro add-on. Your settings and log are kept.
