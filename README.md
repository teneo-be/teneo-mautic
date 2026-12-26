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

SMTP is only used over an encrypted connection. The plugin never sends the relay login or password before STARTTLS has succeeded, on every Mautic version (Symfony 5.4, 6.4 and 7.x). If encryption cannot be set up (for example port 587 is intercepted or STARTTLS is stripped), the send fails with an error that says so, and nothing is sent. Then check the outgoing connection to tlsrelay.teneo.be port 587, or use the API transport below, which always runs over HTTPS.

### Option: the API transport

Instead of SMTP you can send through the Teneo Submission API over HTTPS. Set the scheme to `teneo+api` (`teneo` alone means the same):

`teneo+api://orders:PASSWORD@default`

The user, password and `mailclass` option work as above. Both transports deliver the same message. The API can safely repeat a send: the plugin uses the Message-ID as `idempotence_key`, so Mautic retrying the same message within 4 hours never sends it twice, and a refusal comes back with a reason. SMTP has no such protection. Mime sends through the API carry `return_path`, so the bounce address is the one set on your message.

## 2. Bounces and complaints

Teneo reports what happened to each message by webhook. Setup, once:

1. In the Teneo console open Configure > Webhooks, add an endpoint with the address shown on Settings > Plugins > Teneo (your site URL + `/mailer/callback`, https). Events: bounced, expired, complained. Limit the endpoint to the relay account this Mautic sends through (see below).
2. Copy the secret (starts with `whsec_`) into Settings > Plugins > Teneo > Webhook secret. The field takes more than one secret, separated by spaces; add the new one next to the others.

Or let the plugin do step 1 and 2: save a Teneo API key with the `webhooks` permission in the same settings and run

```
php bin/console mautic:teneo:webhook:setup --test
```

(`--dry-run` shows what would happen, `--replace-secret` gets a new secret for an existing endpoint.) This needs Teneo's webhook API; the plugin works fine without it.

The command limits the endpoint to the relay account this Mautic sends through, never to all accounts. If an endpoint for the same address exists already, the command checks its accounts and corrects them when they are not exactly that one account. It adds the new secret to the saved secrets and leaves the others in place, also with `--replace-secret` (the old secret of that endpoint keeps signing for 24 hours; remove it from the settings after that).

### Which relay account is this Mautic?

Teneo sends a bounce for every relay account of your customer account to every endpoint that asked for it. Mautic must only act on bounces of the account it sends through, otherwise another application on the same Teneo account could suppress your contacts. So the plugin knows its own relay account and ignores (answers 200, changes nothing, logs at info level) every bounce and expiry of another account.

The account is read from the mailer DSN: for `teneo+smtp` the login (`orders`, or `mailclass-orders@tlsrelay.teneo.be`), for `teneo+api` the mail class (the `mailclass` option if you set one, else the login). If your login is not in the `mailclass-<name>` form, fill in Settings > Plugins > Teneo > Relay account; what is filled in there wins over the DSN. When no account can be found, bounces get a 503 (Teneo retries) and the command refuses to create an endpoint.

Complaints are different: a complaint carries no relay account and no address, and Teneo sends it to every endpoint that asked for complaints, whatever its accounts. The plugin applies a complaint only when it can be tied to a message this Mautic sent, through the Mautic hash in `X-Metadata` or in the `Message-ID` (see below). A hash that Mautic does not know changes nothing. An address is never used for a complaint.

If Mautic runs behind a proxy, load balancer or tunnel, set `trusted_proxies` in Mautic's configuration. Mautic serves `/mailer/callback` over https only; without it Mautic does not see that the request came in over https and answers 404, and the Teneo test event fails.

### What happens to each event

| Teneo event | In Mautic |
|---|---|
| `message.bounced`, `suppress: true` | Do Not Contact, reason Bounced; the email stat is marked failed |
| `message.bounced`, `suppress: false` | counted on the email stat (bounce entry and retry count); after 5 the stat is marked failed, like Mautic's own bounce processing; NOT Do Not Contact |
| `message.expired` | same as a soft bounce |
| `message.complained` | Do Not Contact, reason Unsubscribed |
| delivered, opened, clicked, dropped, test | nothing (Mautic tracks opens and clicks itself) |

Teneo sends each event at least once, with the same event id on every retry. Repeating one is harmless for all three kinds: the plugin writes the event id on the bounce entry of the email stat and does not record an id it has seen. Do Not Contact is idempotent as well.

### How an event finds its contact

A Teneo complaint has no recipient address, and Teneo hands back only two message headers, `X-Tag` and `X-Metadata`. So on every message the plugin adds:

- `X-Metadata: {"mh":"<Mautic hashId>","me":<email id>}`: the hashId is the id Mautic keeps per contact per send (it is in your tracking pixel and unsubscribe link, nothing secret is added);
- `Message-ID: <mtc-<hashId>@your-from-domain>`: a second copy, because Teneo also returns the Message-ID in every event;
- `X-Tag: mautic,mautic-email-<id>`.

With the hashId Mautic finds the exact contact and email. A hard bounce of this Mautic's own relay account that has no usable hash falls back to the recipient address. Complaints never do. Headers you set yourself are never overwritten.

Known limit: a complaint can only be linked when the mailbox provider's feedback report contains the original message headers (Microsoft and Yahoo do). A report without them cannot be linked by anyone; the plugin logs it, answers 200 and changes nothing.

### Security

- Signature: Standard Webhooks (`webhook-id`, `webhook-timestamp`, `webhook-signature`), HMAC-SHA256 over `id.timestamp.body`, constant-time comparison, 5 minute tolerance, and the two signatures Teneo sends for 24 hours after a secret replace are both understood.
- Unsigned or wrongly signed requests get 401 and change nothing. No secret saved yet gives 503 (Teneo retries).
- The webhook answers only when the configured mailer DSN is a Teneo one.
- Bounces and expiries of another relay account are acknowledged and ignored (see above).
- The relay login is never sent over an unencrypted connection (see Send).
- The secret and the API key are stored by Mautic's encrypted integration settings. The API key is only ever sent over https.

## Development

```
composer install
vendor/bin/phpunit
```

The unit tests need no Mautic. The tests cover the payload sent to Teneo, retries, the DSN factory, message annotation, signature checks (valid, two signatures, wrong, stale, malformed), event mapping, the handler's answers including the relay account check, and the SMTP encryption check against a throw-away SMTP server on 127.0.0.1.

The Mautic integration tests (`Tests/Integration`) run inside a Mautic installation with its test database: the real handler, recorder, Do Not Contact and settings, signed batches from another account, retried batches, secrets, and the setup command against a mocked console API. See `Tests/Integration/README.txt`. They do not run in the plain checkout.

## Other transports

If Symfony later ships its own `teneo` bridge, only one of the two will answer the `teneo` scheme; use `teneo+smtp` or `teneo+api`, or remove this plugin's factory then.

## License

GPL-3.0-or-later.
