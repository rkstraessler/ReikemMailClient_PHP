# RKMail for WordPress

This plugin routes all WordPress mail sent through `wp_mail()` to one fixed RKMail adapter. It bundles the original `Reikem\RKMail_Client\EmailAPIClient` from this repository, so the WordPress server does not need Composer.

The admin interface is in German.

## Requirements

- WordPress 5.7 or newer
- PHP 8.0 or newer with `ext-curl`
- An RKMail API that supports the optional `reply_to` field

## Installation

1. Download `rkmail-wordpress-<version>.zip` from the [GitHub releases](https://github.com/rkstraessler/ReikemMailClient_PHP/releases).
2. Install it under **Plugins → Add New Plugin → Upload Plugin** and activate it.
3. Open **Settings → RKMail**.
4. Enter the full URL of the RKMail send endpoint, the auth key, the adapter key and a descriptive adapter name.
5. Optionally enter a general AI filter context and save.
6. Send a test mail and check it in the API history.
7. Enable **RKMail für den gesamten WordPress-Mailversand aktivieren** and save.

The sender address and name are defined by the adapter on the API. WordPress `From` headers do not override them. The adapter name in the plugin is a local label; the adapter key selects the actual adapter.

## Scope

- One fixed adapter for system notifications, forms and other plugins.
- One global auth key and adapter key. Stored keys are shown as a fixed mask; an unchanged mask or an empty field keeps the stored value, a new value replaces it, and the clear option removes it.
- Optional general AI filter context with at most 1000 Unicode characters, sent as `filter_context` with every message.
- HTML messages, and plain-text messages wrapped as readable HTML.
- Regular file attachments, including custom attachment names.
- `Reply-To`, To, Cc and Bcc recipients.
- A test mail function and the WordPress events `wp_mail_succeeded` and `wp_mail_failed`.

The plugin uses the official [`pre_wp_mail`](https://developer.wordpress.org/reference/hooks/pre_wp_mail/) filter and does not replace `wp_mail()`. Plugins that send through their own SMTP, PHP `mail()` or HTTP paths are not covered. If another `pre_wp_mail` transport has already handled a message, the plugin does not send it again.

To, Cc and Bcc addresses are deduplicated and submitted as individual API recipients. RKMail stores one queue message per recipient, so there is no shared visible To/Cc list and Bcc addresses stay hidden.

## Delivery feedback

`wp_mail()` returns `true` when the API accepts every unique recipient for further processing. The status `filtering` counts as accepted because the AI review and SMTP delivery run asynchronously. `true` and `wp_mail_succeeded` are therefore not a delivery confirmation.

Rejections, quarantine, partial acceptance, transport errors and incomplete responses return `false` and fire `wp_mail_failed`. There is no automatic retry or fallback delivery, because the API may already have stored messages after a partial acceptance or a timeout. Check the API history before sending again.

`rkmail_wp_result($accepted, $receipt)` fires after every evaluable API response. The receipt contains `queueIds`, `statuses` and `adapter_name`, never access keys.

Multipart MIME messages, CID/inline attachments and thread headers (`In-Reply-To`, `References`) are not supported and are rejected with `wp_mail_failed` instead of being sent incompletely. Custom headers are not forwarded. HTTPS is required; plain HTTP can only be allowed explicitly on a non-production WordPress environment.

## Development

The plugin sources live in `integrations/wordpress/rkmail`. The build copies the client files from `src/` into `client/` and records their SHA-256 checksums in `client/manifest.json`. The generated `client/` directory and the ZIP are not versioned.

Run from the repository root:

```bash
composer test:wordpress
```

Without Composer:

```bash
php integrations/wordpress/build-plugin.php
php tests/wordpress_mail.php
```

Building the ZIP needs the PHP `zip` extension. The output is `integrations/wordpress/dist/rkmail-wordpress-<version>.zip`. Release builds pass `--version=X.Y.Z`, which stamps the release version into the packaged plugin header. Plugin settings are kept when the plugin is deactivated or deleted.
