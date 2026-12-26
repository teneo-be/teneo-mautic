# Changelog

## 1.1.0 - 2026-12-26

Review changes for the Mautic marketplace.

- Account scope. Mautic now knows the Teneo relay account it sends through (from the mailer DSN, or the new setting Relay account). Bounces and expiries of any other relay account are acknowledged with 200, logged at info level and not applied, so another application on the same Teneo account cannot suppress your contacts. Without a known account, bounces get a 503 and Teneo retries.
- `mautic:teneo:webhook:setup` limits the new endpoint to your relay account instead of all accounts, and checks the accounts of an existing endpoint for the same address: it picks one that is scoped right, or corrects the scope. `--account` must name your own relay account. The command refuses to run when the account is unknown.
- The setup command adds a new or rotated secret to the saved secrets instead of replacing the whole field. Secrets of other endpoints keep working.
- Complaints are applied only when their hash belongs to a message this Mautic sent. The recipient address is never used for a complaint.
- Hard bounces and complaints that are linked through the hash are recorded once per event id, like soft bounces. A retried batch no longer adds a second history entry.
- SMTP: the relay login is never sent before the connection is encrypted, on Symfony 5.4, 6.4 and 7.x. If STARTTLS fails or is stripped, the send fails with a clear message that points to the API transport.
- Tests: handler and parser tests for the account check, SMTP tests against a local test server, and Mautic integration tests that run inside a Mautic installation.

Upgrading from 1.0.0: run `php bin/console mautic:teneo:webhook:setup` once. An endpoint registered for all relay accounts is limited to your account. Nothing else is needed; the plugin already ignores other accounts without it. If your login is not in the form `mailclass-<name>`, fill in Relay account in Settings > Plugins > Teneo.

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
