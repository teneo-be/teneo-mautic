<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Command;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use MauticPlugin\TeneoMailerBundle\Api\ConsoleApiClient;
use MauticPlugin\TeneoMailerBundle\Api\ConsoleApiException;
use MauticPlugin\TeneoMailerBundle\Integration\TeneoSettings;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * php bin/console mautic:teneo:webhook:setup
 *
 * OPTIONAL. Creates the webhook endpoint in your Teneo account for this Mautic's /mailer/callback and stores the
 * secret in the plugin settings. Needs the Teneo API key (permission "webhooks") in Settings > Plugins > Teneo.
 * Without it, create the endpoint on the Webhooks page of the Teneo console and paste the secret into the same settings.
 */
final class WebhookSetupCommand extends Command
{
    public const DEFAULT_EVENTS = ['message.bounced', 'message.expired', 'message.complained'];

    public function __construct(
        private readonly TeneoSettings $settings,
        private readonly ConsoleApiClient $api,
        private readonly CoreParametersHelper $coreParametersHelper,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('mautic:teneo:webhook:setup')
            ->setDescription('Create the Teneo webhook endpoint for this Mautic through the Teneo console API (optional)')
            ->addOption('url', null, InputOption::VALUE_REQUIRED, 'The https address Teneo should call. Default: site_url + /mailer/callback')
            ->addOption('account', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only events of this relay account (repeat for more). Default: all relay accounts')
            ->addOption('replace-secret', null, InputOption::VALUE_NONE, 'The endpoint exists already: ask Teneo for a new secret and store it (the old one keeps working for 24 hours)')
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

        $base     = $this->settings->consoleUrl();
        $accounts = array_values(array_filter((array) $input->getOption('account'), 'strlen')) ?: null;

        try {
            $existing = null;
            foreach ($this->api->listWebhooks($base, $apiKey) as $endpoint) {
                if (is_array($endpoint) && ($endpoint['url'] ?? null) === $url) {
                    $existing = $endpoint;
                    break;
                }
            }

            if ($input->getOption('dry-run')) {
                $io->writeln($existing
                    ? sprintf('Would use the existing endpoint %s (%s).', $existing['id'] ?? '?', $existing['state'] ?? '?')
                    : sprintf('Would create an endpoint for %s with events %s.', $url, implode(', ', self::DEFAULT_EVENTS)));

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
                    'mautic-teneo-'.sha1($url.implode(',', self::DEFAULT_EVENTS).implode(',', $accounts ?? [])),
                );
                $secret = $created['secret'] ?? null;
                if (!is_string($secret) || '' === $secret) {
                    $io->error('Teneo created the endpoint but did not return a secret. Replace the secret on the Webhooks page and paste it in Settings > Plugins > Teneo.');

                    return Command::FAILURE;
                }
                $this->settings->saveWebhookSecret($secret);
                $id = (string) ($created['id'] ?? '');
                $io->success(sprintf('Webhook endpoint %s created for %s. The secret is stored in the plugin settings.', $id, $url));
            } else {
                $id = (string) ($existing['id'] ?? '');
                if ($input->getOption('replace-secret')) {
                    $replaced = $this->api->replaceSecret($base, $apiKey, $id);
                    $secret   = $replaced['secret'] ?? null;
                    if (!is_string($secret) || '' === $secret) {
                        $io->error('Teneo did not return a new secret.');

                        return Command::FAILURE;
                    }
                    $this->settings->saveWebhookSecret($secret);
                    $io->success(sprintf('Endpoint %s has a new secret, stored in the plugin settings. The old secret keeps signing for 24 hours.', $id));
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
}
