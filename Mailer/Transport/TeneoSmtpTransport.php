<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Mailer\Transport;

use MauticPlugin\TeneoMailerBundle\Mailer\Message\MessageAnnotator;
use MauticPlugin\TeneoMailerBundle\Mailer\TeneoCredentials;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\RawMessage;

/**
 * SMTP on tlsrelay.teneo.be:587 with STARTTLS, logging in with the relay login. Same message annotation as the API
 * transport, so webhooks can be linked to the contact.
 *
 * The relay only answers on 587 and always offers STARTTLS. Newer Symfony versions can insist on it (setRequireTls);
 * older ones (Mautic 5 runs Symfony 5.4) upgrade the connection whenever the server offers it.
 */
final class TeneoSmtpTransport extends EsmtpTransport
{
    public const DEFAULT_HOST = 'tlsrelay.teneo.be';
    public const DEFAULT_PORT = 587;

    public function __construct(
        TeneoCredentials $credentials,
        ?string $host = null,
        ?int $port = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
        bool $requireTls = true,
    ) {
        $host = (null === $host || '' === $host || 'default' === $host) ? self::DEFAULT_HOST : $host;

        // third argument false: no implicit TLS, the connection starts in clear and is upgraded with STARTTLS
        parent::__construct($host, $port ?? self::DEFAULT_PORT, false, $dispatcher, $logger);

        if ($requireTls && method_exists($this, 'setRequireTls')) {
            $this->setRequireTls(true);
        }

        $this->setUsername($credentials->login);
        $this->setPassword($credentials->password);
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        return parent::send(MessageAnnotator::annotate($message), $envelope);
    }
}
