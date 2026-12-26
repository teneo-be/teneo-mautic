<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\EventSubscriber;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Event\TransportWebhookEvent;
use MauticPlugin\TeneoMailerBundle\Integration\RelayAccountResolver;
use MauticPlugin\TeneoMailerBundle\Integration\TeneoSettings;
use MauticPlugin\TeneoMailerBundle\Mailer\Factory\TeneoTransportFactory;
use MauticPlugin\TeneoMailerBundle\Webhook\WebhookHandler;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mautic has one public callback address for every mail provider: /mailer/callback. It fires
 * TransportWebhookEvent and the first listener that sets a response wins. This listener answers only when the request
 * is a Teneo (Standard Webhooks) request and the configured mailer DSN is a Teneo one.
 */
final class CallbackSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly WebhookHandler $handler,
        private readonly TeneoSettings $settings,
        private readonly CoreParametersHelper $coreParametersHelper,
        private readonly RelayAccountResolver $relayAccount,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [EmailEvents::ON_TRANSPORT_WEBHOOK => 'onTransportWebhook'];
    }

    public function onTransportWebhook(TransportWebhookEvent $event): void
    {
        $request = $event->getRequest();

        if (!$request->headers->has('webhook-signature') || !$request->headers->has('webhook-id')) {
            return; // not a Standard Webhooks request, some other transport's callback
        }
        if (!self::isTeneoDsn((string) $this->coreParametersHelper->get('mailer_dsn'))) {
            return;
        }

        $headers = [];
        foreach (['webhook-id', 'webhook-timestamp', 'webhook-signature'] as $name) {
            $headers[$name] = (string) $request->headers->get($name, '');
        }

        $result = $this->handler->handle($request->getContent(), $headers, $this->settings->webhookSecrets(), time(), $this->relayAccount->resolve());

        $response = new Response($result->body, $result->status, ['Content-Type' => 'application/json']);
        $event->setResponse($response);
    }

    public static function isTeneoDsn(string $dsn): bool
    {
        $scheme = strtolower((string) strstr($dsn, ':', true));

        return in_array($scheme, [TeneoTransportFactory::SCHEME_DEFAULT, TeneoTransportFactory::SCHEME_API, TeneoTransportFactory::SCHEME_SMTP], true);
    }
}
