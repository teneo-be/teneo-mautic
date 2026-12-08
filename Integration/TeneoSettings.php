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
        $raw = (string) ($this->keys()[ConfigAuthType::FIELD_WEBHOOK_SECRET] ?? '');

        return array_values(array_filter(preg_split('/[\s,]+/', trim($raw)) ?: [], static fn (string $s): bool => '' !== $s));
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

    public function saveWebhookSecret(string $secret): void
    {
        $integration   = $this->integrationsHelper->getIntegration(TeneoMailerIntegration::NAME);
        $configuration = $integration->getIntegrationConfiguration();
        $keys          = $configuration->getApiKeys();
        $keys          = is_array($keys) ? $keys : [];
        $keys[ConfigAuthType::FIELD_WEBHOOK_SECRET] = $secret;
        $configuration->setApiKeys($keys);
        $this->integrationsHelper->saveIntegrationConfiguration($configuration);
    }

    /**
     * @return array<string, mixed>
     */
    private function keys(): array
    {
        try {
            $integration = $this->integrationsHelper->getIntegration(TeneoMailerIntegration::NAME);
            $keys        = $integration->getIntegrationConfiguration()->getApiKeys();
        } catch (IntegrationNotFoundException) {
            return [];
        }

        return is_array($keys) ? $keys : [];
    }
}
