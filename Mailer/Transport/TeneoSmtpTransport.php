<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Mailer\Transport;

use MauticPlugin\TeneoMailerBundle\Mailer\Message\MessageAnnotator;
use MauticPlugin\TeneoMailerBundle\Mailer\TeneoCredentials;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Symfony\Component\Mime\RawMessage;

/**
 * SMTP on tlsrelay.teneo.be:587 with STARTTLS, logging in with the relay login. Same message annotation as the API
 * transport, so webhooks can be linked to the contact.
 *
 * The relay only answers on 587 and always offers STARTTLS. Encryption is required on every Symfony version. Symfony's
 * own setRequireTls() exists only from 6.x on (Mautic 5 runs 5.4), so it is not used: executeCommand() refuses the
 * AUTH command while the connection is not encrypted. The login and password are therefore never written to a plain
 * connection, and the error message is the same on every version. Every login mechanism starts with an AUTH command,
 * so none gets through.
 */
final class TeneoSmtpTransport extends EsmtpTransport
{
    public const DEFAULT_HOST = 'tlsrelay.teneo.be';
    public const DEFAULT_PORT = 587;

    private bool $requireTls;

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

        $this->requireTls = $requireTls;

        $this->setUsername($credentials->login);
        $this->setPassword($credentials->password);
    }

    public function executeCommand(string $command, array $codes): string
    {
        if ($this->requireTls && 0 === stripos($command, 'AUTH') && !self::isEncrypted($this->getStream())) {
            throw new TransportException('The connection to the Teneo relay is not encrypted, so the login was not sent and no mail was sent. Check that outgoing port 587 is open and not intercepted, or use the teneo+api scheme (HTTPS) instead of teneo+smtp.');
        }

        return parent::executeCommand($command, $codes);
    }

    /**
     * True only when TLS is active on the open socket (after STARTTLS, or implicit TLS). Anything that cannot be
     * established counts as not encrypted.
     */
    private static function isEncrypted(AbstractStream $stream): bool
    {
        try {
            $resource = (new \ReflectionProperty(AbstractStream::class, 'stream'))->getValue($stream);
        } catch (\ReflectionException) {
            return false;
        }

        return is_resource($resource) && isset(stream_get_meta_data($resource)['crypto']);
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        return parent::send(MessageAnnotator::annotate($message), $envelope);
    }
}
