<?php

declare(strict_types=1);

use MauticPlugin\TeneoMailerBundle\Api\ConsoleApiClient;
use MauticPlugin\TeneoMailerBundle\Command\WebhookSetupCommand;
use MauticPlugin\TeneoMailerBundle\EventSubscriber\CallbackSubscriber;
use MauticPlugin\TeneoMailerBundle\Form\Type\ConfigAuthType;
use MauticPlugin\TeneoMailerBundle\Integration\Support\ConfigSupport;
use MauticPlugin\TeneoMailerBundle\Integration\RelayAccountResolver;
use MauticPlugin\TeneoMailerBundle\Integration\TeneoIntegration;
use MauticPlugin\TeneoMailerBundle\Integration\TeneoSettings;
use MauticPlugin\TeneoMailerBundle\Mailer\Factory\TeneoTransportFactory;
use MauticPlugin\TeneoMailerBundle\Model\MauticFailureRecorder;
use MauticPlugin\TeneoMailerBundle\Webhook\WebhookHandler;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return function (ContainerConfigurator $configurator): void {
    $services = $configurator->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        ->public();

    // Only classes that need to be services are listed. The transports, the value objects and the webhook helpers
    // are plain PHP and are created by the factory or by the handler.
    $services->set(TeneoTransportFactory::class)->tag('mailer.transport_factory');

    $services->set(MauticFailureRecorder::class);
    $services->set(WebhookHandler::class)
        ->arg('$recorder', service(MauticFailureRecorder::class))
        ->arg('$logger', service('monolog.logger.mautic'));
    $services->set(TeneoSettings::class);
    $services->set(RelayAccountResolver::class);
    $services->set(CallbackSubscriber::class);

    $services->set(TeneoIntegration::class);
    $services->set(ConfigSupport::class);
    $services->set(ConfigAuthType::class);

    // Mautic finds an integration by the file name Integration/<Name>Integration.php and the service id mautic.integration.<name>
    $services->alias('mautic.integration.teneo', TeneoIntegration::class);
    $services->alias('mautic.integration.teneo.config', ConfigSupport::class);

    $services->set(ConsoleApiClient::class)->arg('$client', null);
    $services->set(WebhookSetupCommand::class);
};
