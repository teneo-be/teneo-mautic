<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Integration\Support;

use Mautic\IntegrationsBundle\DTO\Note;
use Mautic\IntegrationsBundle\Integration\DefaultConfigFormTrait;
use Mautic\IntegrationsBundle\Integration\Interfaces\ConfigFormAuthInterface;
use Mautic\IntegrationsBundle\Integration\Interfaces\ConfigFormInterface;
use Mautic\IntegrationsBundle\Integration\Interfaces\ConfigFormNotesInterface;
use MauticPlugin\TeneoMailerBundle\Form\Type\ConfigAuthType;
use MauticPlugin\TeneoMailerBundle\Integration\TeneoMailerIntegration;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class ConfigSupport extends TeneoMailerIntegration implements ConfigFormInterface, ConfigFormAuthInterface, ConfigFormNotesInterface
{
    use DefaultConfigFormTrait;

    public function __construct(
        private readonly RouterInterface $router,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function getAuthConfigFormName(): string
    {
        return ConfigAuthType::class;
    }

    public function getAuthorizationNote(): ?Note
    {
        $url = $this->router->generate('mautic_mailer_transport_callback', [], UrlGeneratorInterface::ABSOLUTE_URL);

        return new Note(
            $this->translator->trans('mautic.teneo.config.note.callback', ['%url%' => htmlspecialchars($url, ENT_QUOTES)]),
            Note::TYPE_INFO
        );
    }

    public function getFeaturesNote(): ?Note
    {
        return null;
    }

    public function getFieldMappingNote(): ?Note
    {
        return null;
    }
}
