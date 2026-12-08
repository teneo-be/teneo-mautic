<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Mailer\Factory;

use MauticPlugin\TeneoMailerBundle\Mailer\TeneoCredentials;
use MauticPlugin\TeneoMailerBundle\Mailer\Transport\TeneoApiTransport;
use MauticPlugin\TeneoMailerBundle\Mailer\Transport\TeneoSmtpTransport;
use Symfony\Component\Mailer\Exception\IncompleteDsnException;
use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;
use Symfony\Component\Mailer\Transport\AbstractTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * DSN schemes:
 *   teneo+api://orders:PASSWORD@default    Submission API over HTTPS (also written teneo://)
 *   teneo+smtp://orders:PASSWORD@default   SMTP, tlsrelay.teneo.be port 587, STARTTLS
 *
 * The user is the short name of the relay account ("orders") or the whole login (mailclass-orders@tlsrelay.teneo.be,
 * with the "@" written as %40). Options: mailclass=<name> overrides the mail class. A host other than "default" and a
 * port replace tlsrelay.teneo.be.
 */
final class TeneoTransportFactory extends AbstractTransportFactory
{
    public const SCHEME_DEFAULT = 'teneo';
    public const SCHEME_API     = 'teneo+api';
    public const SCHEME_SMTP    = 'teneo+smtp';

    public function create(Dsn $dsn): TransportInterface
    {
        $scheme = $dsn->getScheme();

        if (!in_array($scheme, $this->getSupportedSchemes(), true)) {
            throw new UnsupportedSchemeException($dsn, 'teneo', $this->getSupportedSchemes());
        }

        try {
            $credentials = TeneoCredentials::fromDsnParts($this->getUser($dsn), $this->getPassword($dsn), $dsn->getOption('mailclass'));
        } catch (\InvalidArgumentException $e) {
            throw new IncompleteDsnException($e->getMessage());
        }

        $host = $dsn->getHost();
        $port = $dsn->getPort();

        // Two options exist only to test against a stub on your own machine: scheme=http (API) and require_tls=0 (SMTP).
        // They are refused for every host except loopback, so credentials can never go to the real relay in clear.
        $insecure = 'http' === $dsn->getOption('scheme', 'https') || \in_array((string) $dsn->getOption('require_tls', '1'), ['0', 'false'], true);
        if ($insecure && !self::isLoopback($host)) {
            throw new IncompleteDsnException('The options scheme=http and require_tls=0 are only allowed for 127.0.0.1 and localhost.');
        }

        if (self::SCHEME_SMTP === $scheme) {
            return new TeneoSmtpTransport($credentials, $host, $port, $this->dispatcher, $this->logger, !\in_array((string) $dsn->getOption('require_tls', '1'), ['0', 'false'], true));
        }

        return (new TeneoApiTransport($credentials, $this->client, $this->dispatcher, $this->logger))
            ->setHost($host)
            ->setPort($port)
            ->setScheme('http' === $dsn->getOption('scheme', 'https') ? 'http' : 'https');
    }

    private static function isLoopback(string $host): bool
    {
        return \in_array(strtolower($host), ['127.0.0.1', 'localhost', '[::1]', '::1'], true);
    }

    /**
     * @return string[]
     */
    protected function getSupportedSchemes(): array
    {
        return [self::SCHEME_DEFAULT, self::SCHEME_API, self::SCHEME_SMTP];
    }
}
