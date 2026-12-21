=== Maven Mails ===
Contributors: mediamaven
Tags: email, smtp, wp_mail, transactional, mail
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 8.2
Stable tag: 0.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send all WordPress email through the Maven Mails API.

== Description ==

Maven Mails replaces the way WordPress sends email. Every message sent with `wp_mail()` (WooCommerce orders, contact forms, password resets) is delivered through your Maven Mails account instead of the server's PHP mail.

* Settings under Settings > Maven Mails: API URL, API key, sender address.
* The sender address is checked when you save: it must be one of the sender profiles of your Maven Mails account (add it in the domain's screen there), otherwise the settings are not saved.
* Mail from plugins that set their own `From:` address (WooCommerce, forms) is sent from the configured address, keeping the display name from the header.
* A "send test email" button.
* Attachments are read from disk and checked against the API limits (10 files, 10 MB in total) before sending.
* A failed send is retried once, then logged with the reason and reported to WordPress through the `wp_mail_failed` action.
* A log page (Settings > Maven Mails - log) with the latest failures and the last 100 messages.

Until the API URL and key are saved, the plugin does nothing and WordPress sends mail as usual.

== Installation ==

1. Copy the plugin folder to `wp-content/plugins/maven-mails`.
2. Run `composer install --no-dev` inside it (the Maven Mails PHP client, `media-maven/mails`, is installed into `vendor`).
3. Activate the plugin and open Settings > Maven Mails.
4. Enter the API URL, your API key and a sender address that is a sender profile of your account, then save.

For development inside the monorepo, `composer.json` points `media-maven/mails` at the sibling `../client-php` directory.

== Frequently Asked Questions ==

= Why was my sender address rejected on save? =

The address is not a sender profile of your Maven Mails account. Add it as a profile in the domain's screen there (the domain must be verified), then save again.

= Why is the From address of some emails different from the one in the plugin that sent it? =

Only sender profiles may send. When a plugin sets another From address, the configured sender address is used instead and the display name is kept.

= Which headers are forwarded? =

From, Cc, Bcc, Reply-To, Content-Type (HTML or plain text), List-Unsubscribe, List-Unsubscribe-Post, X-Entity-Ref-ID, In-Reply-To and References. The API does not accept other custom headers, so they are dropped.

= Does it support attachments given as a name => path map? =

Yes, as well as a plain list of paths. Files must exist on the server's disk.

== Changelog ==

= 0.4.0 =
* Simpler setup: paste the API key and click "התחבר"; the API URL is filled in. The sender is then picked from the account's sender profiles (the only one is picked by itself).
* Until a sender is picked the plugin leaves wp_mail() alone, so the site's mail keeps going as before, and the screen says so.
* The test mail goes to an address you type (your own by default) and says where it went; API errors are explained in Hebrew.
* The sender field also takes a name and an address without angle brackets, and an address that is not a profile lists the account's profiles.
* Ships with the PHP client 0.4.0 (the `track` option for open and click tracking).

= 0.3.0 =
* Ships with the PHP client 0.3.0 (webhook signature verification). Sending is unchanged.

= 0.2.0 =
* The sender address must be a sender profile of the Maven Mails account (it was: any address on a verified domain).
* A `From:` header with another address is sent from the configured address, keeping its display name.

= 0.1.0 =
* First release.
