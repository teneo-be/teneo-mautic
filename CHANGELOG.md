# Changelog

## 1.0.0 - 2026-12-09

- Proven end to end on Mautic 7: a real Teneo bounce reaches Do Not Contact through the signed webhook.
- README: use the short relay account name in the DSN; note on `trusted_proxies` when Mautic runs behind a proxy.

## 0.1.0 - 2026-12-09

First public release.

- Teneo as a named email transport for Mautic 5, 6 and 7: `teneo+smtp://` (SMTP on tlsrelay.teneo.be port 587 with STARTTLS) and `teneo+api://` (Teneo Submission API over HTTPS, also written `teneo://`).
- The API transport sends the Message-ID as `idempotence_key`, so a repeated send is never delivered twice within 4 hours. Mime sends carry `return_path`.
- Every message gets `X-Metadata`, `X-Tag` and a `Message-ID` that carry the Mautic contact hash and email id, so events can be linked back to the exact contact.
- Webhook receiver on Mautic's `/mailer/callback`: Standard Webhooks signature check (HMAC-SHA256, 5 minute tolerance, two signatures during a secret replace), 401 for bad signatures.
- Bounces and complaints feed Mautic: hard bounces become Do Not Contact (Bounced), soft bounces and expiries are counted on the email stat, complaints become Do Not Contact (Unsubscribed). Repeated events are harmless.
- Settings page (Settings > Plugins > Teneo) for the webhook secret and an optional API key, and the command `php bin/console mautic:teneo:webhook:setup` that creates the webhook for you.
