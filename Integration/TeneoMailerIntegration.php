<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Integration;

use Mautic\IntegrationsBundle\Integration\BasicIntegration;
use Mautic\IntegrationsBundle\Integration\Interfaces\BasicInterface;

class TeneoMailerIntegration extends BasicIntegration implements BasicInterface
{
    public const NAME = 'Teneo';

    public function getName(): string
    {
        return self::NAME;
    }

    public function getDisplayName(): string
    {
        return 'Teneo';
    }

    public function getIcon(): string
    {
        return 'plugins/TeneoMailerBundle/Assets/img/teneo.png';
    }
}
