# Teneo for Mautic

Send Mautic email through [Teneo](https://www.teneo.be) (Belgian SMTP relay) and let Teneo tell Mautic about bounces and spam complaints, so those contacts become Do Not Contact.

Works with Mautic 5, 6 and 7 (PHP 8.1 or newer, Symfony Mailer 5.4 to 7.4).

## What you get

- A named transport: `teneo+smtp://` (recommended: SMTP on tlsrelay.teneo.be port 587 with STARTTLS) and, as an option, `teneo+api://` (Teneo Submission API over HTTPS, also written `teneo://`).
- A webhook receiver on Mautic's own callback address (`/mailer/callback`) that checks Teneo's signature and writes Do Not Contact records.
- A settings page (Settings > Plugins > Teneo) for the webhook secret, and an optional command that creates the webhook for you.

## Install

```
composer require teneo/teneo-mautic
php bin/console cache:clear
php bin/console mautic:plugins:reload
```

Run these from the Mautic root.

Without Composer: put the folder in `docroot/plugins/TeneoMailerBundle`, then run the last two commands. Open Settings > Plugins once so Mautic lists "Teneo".

## 1. Send

Create a relay account in the Teneo console (Relay accounts). You get a login `mailclass-<name>@tlsrelay.teneo.be` and a password. In Mautic go to Configuration > Email Settings and fill the DSN fields:

| Field | Value |
|---|---|
| Scheme | `teneo+smtp` |
| Host | `default` |
| User | the short name, for example `orders` |
| Password | the relay password |

As a DSN string: `teneo+smtp://orders:PASSWORD@default`. Use the short name, not the full login: the full login contains an `@`, and the `%40` it needs in a DSN can be read by Mautic as a setting name in its configuration file, which stops Mautic from loading. Option `mailclass=<name>` overrides the mail class if it cannot be read from the login. A host other than `default` and a port replace tlsrelay.teneo.be and 587.

The "From" domain must be an authenticated domain in your Teneo account, otherwise the mail is not DKIM signed.

### Option: the API transport

Instead of SMTP you can send through the Teneo Submission API over HTTPS. Set the scheme to `teneo+api` (`teneo` alone means the same):

`teneo+api://orders:PASSWORD@default`

The user, password and `mailclass` option work as above. Both transports deliver the same message. The API can safely repeat a send: the plugin uses the Message-ID as `idempotence_key`, so Mautic retrying the same message within 4 hours never sends it twice, and a refusal comes back with a reason. SMTP has no such protection. Mime sends through the API carry `return_path`, so the bounce address is the one set on your message.

## 2. Bounces and complaints

Teneo reports what happened to each message by webhook. Setup, once:

1. In the Teneo console open Configure > Webhooks, add an endpoint with the address shown on Settings > Plugins > Teneo (your site URL + `/mailer/callback`, https). Events: bounced, expired, complained.
2. Copy the secret (starts with `whsec_`) into Settings > Plugins > Teneo > Webhook secret.

Or let the plugin do step 1 and 2: save a Teneo API key with the `webhooks` permission in the same settings and run

```
php bin/console mautic:teneo:webhook:setup --test
```

(`--dry-run` shows what would happen, `--replace-secret` gets a new secret for an existing endpoint, `--account=<name>` limits it to one relay account.) This needs Teneo's webhook API; the plugin works fine without it.

If Mautic runs behind a proxy, load balancer or tunnel, set `trusted_proxies` in Mautic's configuration. Mautic serves `/mailer/callback` over https only; without it Mautic does not see that the request came in over https and answers 404, and the Teneo test event fails.

### What happens to each event

| Teneo event | In Mautic |
|---|---|
| `message.bounced`, `suppress: true` | Do Not Contact, reason Bounced; the email stat is marked failed |
| `message.bounced`, `suppress: false` | counted on the email stat (bounce entry and retry count); after 5 the stat is marked failed, like Mautic's own bounce processing; NOT Do Not Contact |
| `message.expired` | same as a soft bounce |
| `message.complained` | Do Not Contact, reason Unsubscribed |
| delivered, opened, clicked, dropped, test | nothing (Mautic tracks opens and clicks itself) |

Teneo sends each event at least once. Repeating one is harmless: the soft bounce count remembers event ids, Do Not Contact is idempotent.

### How an event finds its contact

A Teneo complaint has no recipient address, and Teneo hands back only two message headers, `X-Tag` and `X-Metadata`. So on every message the plugin adds:

- `X-Metadata: {"mh":"<Mautic hashId>","me":<email id>}`: the hashId is the id Mautic keeps per contact per send (it is in your tracking pixel and unsubscribe link, nothing secret is added);
- `Message-ID: <mtc-<hashId>@your-from-domain>`: a second copy, because Teneo also returns the Message-ID in every event;
- `X-Tag: mautic,mautic-email-<id>`.

With the hashId Mautic finds the exact contact and email. Bounces also carry the recipient address and fall back to it. Headers you set yourself are never overwritten.

Known limit: a complaint can only be linked when the mailbox provider's feedback report contains the original message headers (Microsoft and Yahoo do). A report without them cannot be linked by anyone; the plugin logs it, answers 200 and changes nothing.

### Security

- Signature: Standard Webhooks (`webhook-id`, `webhook-timestamp`, `webhook-signature`), HMAC-SHA256 over `id.timestamp.body`, constant-time comparison, 5 minute tolerance, and the two signatures Teneo sends for 24 hours after a secret replace are both understood.
- Unsigned or wrongly signed requests get 401 and change nothing. No secret saved yet gives 503 (Teneo retries).
- The webhook answers only when the configured mailer DSN is a Teneo one.
- The secret and the API key are stored by Mautic's encrypted integration settings. The API key is only ever sent over https.

## Development

```
composer install
vendor/bin/phpunit
```

The unit tests need no Mautic. The tests cover the payload sent to Teneo, retries, the DSN factory, message annotation, signature checks (valid, two signatures, wrong, stale, malformed), event mapping and the handler's answers.

## Other transports

If Symfony later ships its own `teneo` bridge, only one of the two will answer the `teneo` scheme; use `teneo+smtp` or `teneo+api`, or remove this plugin's factory then.

## License

GPL-3.0-or-later.
