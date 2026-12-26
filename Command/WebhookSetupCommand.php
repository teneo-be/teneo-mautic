<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Command;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use MauticPlugin\TeneoMailerBundle\Api\ConsoleApiClient;
use MauticPlugin\TeneoMailerBundle\Api\ConsoleApiException;
use MauticPlugin\TeneoMailerBundle\Integration\RelayAccountResolver;
use MauticPlugin\TeneoMailerBundle\Integration\TeneoSettings;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * php bin/console mautic:teneo:webhook:setup
 *
 * OPTIONAL. Creates the webhook endpoint in your Teneo account for this Mautic's /mailer/callback and adds its
 * secret to the plugin settings (secrets of other endpoints stay). The endpoint is limited to the one relay account
 * this Mautic sends through; an existing endpoint for the same address with another scope is corrected. Needs the Teneo API key (permission "webhooks") in Settings > Plugins > Teneo.
 * Without it, create the endpoint on the Webhooks page of the Teneo console and paste the secret into the same settings.
 */
final class WebhookSetupCommand extends Command
{
    public const DEFAULT_EVENTS = ['message.bounced', 'message.expired', 'message.complained'];

    public function __construct(
        private readonly TeneoSettings $settings,
        private readonly ConsoleApiClient $api,
        private readonly CoreParametersHelper $coreParametersHelper,
        private readonly RelayAccountResolver $relayAccount,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('mautic:teneo:webhook:setup')
            ->setDescription('Create the Teneo webhook endpoint for this Mautic through the Teneo console API (optional)')
            ->addOption('url', null, InputOption::VALUE_REQUIRED, 'The https address Teneo should call. Default: site_url + /mailer/callback')
            ->addOption('account', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'The relay account this Mautic sends through. Default: read from the mailer DSN or the plugin settings. Must be that account, because events of any other account are ignored')
            ->addOption('replace-secret', null, InputOption::VALUE_NONE, 'The endpoint exists already: ask Teneo for a new secret and add it to the saved secrets (the old one keeps working for 24 hours)')
            ->addOption('test', null, InputOption::VALUE_NONE, 'Send a test event to the endpoint afterwards')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would happen, change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $apiKey = $this->settings->apiKey();
        if (null === $apiKey) {
            $io->error('No Teneo API key is saved. Add one in Settings > Plugins > Teneo, or create the webhook by hand on the Webhooks page of the Teneo console and paste its secret in the same settings.');

            return Command::FAILURE;
        }

        $url = (string) ($input->getOption('url') ?: rtrim((string) $this->coreParametersHelper->get('site_url'), '/').'/mailer/callback');
        if (!str_starts_with($url, 'https://')) {
            $io->error(sprintf('Teneo only calls https addresses. "%s" is not one. Set site_url to your https address or pass --url.', $url));

            return Command::FAILURE;
        }

        $own = $this->relayAccount->resolve();
        if (null === $own) {
            $io->error('Cannot tell which Teneo relay account this Mautic sends through. Use a Teneo mailer DSN (teneo+smtp://orders:PASSWORD@default) or fill in Relay account in Settings > Plugins > Teneo. The webhook is never created for all accounts.');

            return Command::FAILURE;
        }
        $given = array_values(array_filter((array) $input->getOption('account'), 'strlen'));
        foreach ($given as $name) {
            if (0 !== strcasecmp($name, $own)) {
                $io->error(sprintf('This Mautic sends through the relay account "%s", not "%s". Events of any other account are ignored, so the endpoint would be useless.', $own, $name));

                return Command::FAILURE;
            }
        }

        $base     = $this->settings->consoleUrl();
        $accounts = [$own];

        try {
            // Same address is not enough: prefer an endpoint that is limited to our account, else take the first one
            // with this address and correct its scope.
            $existing = null;
            foreach ($this->api->listWebhooks($base, $apiKey) as $endpoint) {
                if (!is_array($endpoint) || ($endpoint['url'] ?? null) !== $url) {
                    continue;
                }
                if (self::scopeIsOnly($endpoint, $own)) {
                    $existing = $endpoint;
                    break;
                }
                $existing ??= $endpoint;
            }
            $needsScope = null !== $existing && !self::scopeIsOnly($existing, $own);

            if ($input->getOption('dry-run')) {
                $io->writeln($existing
                    ? sprintf('Would use the existing endpoint %s (%s)%s.', $existing['id'] ?? '?', $existing['state'] ?? '?', $needsScope ? sprintf(' and limit it to relay account "%s" (now: %s)', $own, self::describeScope($existing)) : '')
                    : sprintf('Would create an endpoint for %s with events %s, limited to relay account "%s".', $url, implode(', ', self::DEFAULT_EVENTS), $own));

                return Command::SUCCESS;
            }

            if (null === $existing) {
                $created = $this->api->createWebhook(
                    $base,
                    $apiKey,
                    $url,
                    self::DEFAULT_EVENTS,
                    $accounts,
                    'Mautic (plugin TeneoMailerBundle)',
                    'mautic-teneo-'.sha1($url.implode(',', self::DEFAULT_EVENTS).implode(',', $accounts)),
                );
                $secret = $created['secret'] ?? null;
                if (!is_string($secret) || '' === $secret) {
                    $io->error('Teneo created the endpoint but did not return a secret. Replace the secret on the Webhooks page and paste it in Settings > Plugins > Teneo.');

                    return Command::FAILURE;
                }
                $this->settings->addWebhookSecret($secret);
                $id = (string) ($created['id'] ?? '');
                $io->success(sprintf('Webhook endpoint %s created for %s, limited to relay account "%s". The secret is added to the plugin settings; other saved secrets are untouched.', $id, $url, $own));
            } else {
                $id = (string) ($existing['id'] ?? '');
                if ($needsScope) {
                    $before  = self::describeScope($existing);
                    $updated = $this->api->updateAccounts($base, $apiKey, $id, $accounts);
                    if (array_key_exists('accounts', $updated) && !self::scopeIsOnly($updated, $own)) {
                        $io->error(sprintf('Teneo did not limit endpoint %s to relay account "%s" (answered: %s). Change it on the Webhooks page of the Teneo console.', $id, $own, self::describeScope($updated)));

                        return Command::FAILURE;
                    }
                    $io->success(sprintf('Endpoint %s was %s; it is now limited to relay account "%s".', $id, $before, $own));
                }
                if ($input->getOption('replace-secret')) {
                    $replaced = $this->api->replaceSecret($base, $apiKey, $id);
                    $secret   = $replaced['secret'] ?? null;
                    if (!is_string($secret) || '' === $secret) {
                        $io->error('Teneo did not return a new secret.');

                        return Command::FAILURE;
                    }
                    $this->settings->addWebhookSecret($secret);
                    $io->success(sprintf('Endpoint %s has a new secret, added to the plugin settings. The old secret keeps signing for 24 hours; remove it from the settings after that. Secrets of other endpoints are untouched.', $id));
                } else {
                    $io->note(sprintf('Endpoint %s exists already (%s). Teneo shows a secret only once; if this plugin has none saved, run again with --replace-secret.', $id, $existing['state'] ?? 'unknown state'));
                }
            }

            if ($input->getOption('test') && '' !== $id) {
                $test = $this->api->testWebhook($base, $apiKey, $id);
                $io->writeln('Test event: '.(($test['ok'] ?? false) ? 'delivered' : 'FAILED').' - '.($test['message'] ?? ''));
                if (!($test['ok'] ?? false)) {
                    return Command::FAILURE;
                }
            }
        } catch (ConsoleApiException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * True when the endpoint is limited to exactly this one relay account (names compare without case).
     *
     * @param array<string, mixed> $endpoint
     */
    private static function scopeIsOnly(array $endpoint, string $account): bool
    {
        $accounts = $endpoint['accounts'] ?? null;

        return is_array($accounts) && 1 === count($accounts) && is_string(reset($accounts)) && 0 === strcasecmp((string) reset($accounts), $account);
    }

    /**
     * @param array<string, mixed> $endpoint
     */
    private static function describeScope(array $endpoint): string
    {
        $accounts = $endpoint['accounts'] ?? null;

        return is_array($accounts) && [] !== $accounts ? 'limited to '.implode(', ', array_map('strval', $accounts)) : 'open to all relay accounts';
    }
}
