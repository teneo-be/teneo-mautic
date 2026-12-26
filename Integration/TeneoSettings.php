<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Integration;

use Mautic\IntegrationsBundle\Exception\IntegrationNotFoundException;
use Mautic\IntegrationsBundle\Helper\IntegrationsHelper;
use MauticPlugin\TeneoMailerBundle\Form\Type\ConfigAuthType;

/**
 * Reads the keys the user saved on Settings > Plugins > Teneo (decrypted by Mautic).
 */
class TeneoSettings
{
    public const DEFAULT_CONSOLE_URL = 'https://console.teneo.be';

    public function __construct(private readonly IntegrationsHelper $integrationsHelper)
    {
    }

    /**
     * One or more whsec_ secrets, separated by spaces, commas or new lines (more than one when you run several endpoints).
     *
     * @return string[]
     */
    public function webhookSecrets(): array
    {
        return self::splitSecrets((string) ($this->keys()[ConfigAuthType::FIELD_WEBHOOK_SECRET] ?? ''));
    }

    public function apiKey(): ?string
    {
        $key = trim((string) ($this->keys()[ConfigAuthType::FIELD_API_KEY] ?? ''));

        return '' === $key ? null : $key;
    }

    public function consoleUrl(): string
    {
        $url = rtrim(trim((string) ($this->keys()[ConfigAuthType::FIELD_CONSOLE_URL] ?? '')), '/');

        return '' === $url ? self::DEFAULT_CONSOLE_URL : $url;
    }

    /**
     * The relay account name typed in the settings. It wins over the account read from the mailer DSN. Null when empty.
     */
    public function relayAccount(): ?string
    {
        $name = trim((string) ($this->keys()[ConfigAuthType::FIELD_RELAY_ACCOUNT] ?? ''));

        return '' === $name ? null : $name;
    }

    /**
     * Adds a secret to the saved ones. The secrets of other endpoints stay, and a secret that is saved already is not
     * added twice. Written with single spaces, because the settings field is a one line input.
     */
    public function addWebhookSecret(string $secret): void
    {
        $secret = trim($secret);
        if ('' === $secret) {
            return;
        }

        $integration   = $this->integrationsHelper->getIntegration(TeneoIntegration::NAME);
        $configuration = $integration->getIntegrationConfiguration();
        $keys          = $configuration->getApiKeys();
        $keys          = is_array($keys) ? $keys : [];

        $secrets = self::splitSecrets((string) ($keys[ConfigAuthType::FIELD_WEBHOOK_SECRET] ?? ''));
        if (!in_array($secret, $secrets, true)) {
            $secrets[] = $secret;
        }

        $keys[ConfigAuthType::FIELD_WEBHOOK_SECRET] = implode(' ', $secrets);
        $configuration->setApiKeys($keys);
        $this->integrationsHelper->saveIntegrationConfiguration($configuration);
    }

    /**
     * @return string[]
     */
    public static function splitSecrets(string $raw): array
    {
        return array_values(array_filter(preg_split('/[\s,]+/', trim($raw)) ?: [], static fn (string $s): bool => '' !== $s));
    }

    /**
     * @return array<string, mixed>
     */
    private function keys(): array
    {
        try {
            $integration = $this->integrationsHelper->getIntegration(TeneoIntegration::NAME);
            $keys        = $integration->getIntegrationConfiguration()->getApiKeys();
        } catch (IntegrationNotFoundException) {
            return [];
        }

        return is_array($keys) ? $keys : [];
    }
}
