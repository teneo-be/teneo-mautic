<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Tests\Unit\Mailer;

use MauticPlugin\TeneoMailerBundle\Mailer\Factory\TeneoTransportFactory;
use MauticPlugin\TeneoMailerBundle\Mailer\TeneoCredentials;
use MauticPlugin\TeneoMailerBundle\Mailer\Transport\TeneoApiTransport;
use MauticPlugin\TeneoMailerBundle\Mailer\Transport\TeneoSmtpTransport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\IncompleteDsnException;
use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Dsn;

final class TeneoTransportFactoryTest extends TestCase
{
    private function factory(): TeneoTransportFactory
    {
        return new TeneoTransportFactory();
    }

    public function testSupportsTheThreeSchemes(): void
    {
        foreach (['teneo', 'teneo+api', 'teneo+smtp'] as $scheme) {
            self::assertTrue($this->factory()->supports(new Dsn($scheme, 'default', 'orders', 'pw')), $scheme);
        }
        foreach (['smtp', 'teneo+https', 'sendgrid'] as $scheme) {
            self::assertFalse($this->factory()->supports(new Dsn($scheme, 'default', 'orders', 'pw')), $scheme);
        }
    }

    public function testApiSchemes(): void
    {
        self::assertInstanceOf(TeneoApiTransport::class, $this->factory()->create(Dsn::fromString('teneo+api://orders:pw@default')));
        self::assertInstanceOf(TeneoApiTransport::class, $this->factory()->create(Dsn::fromString('teneo://orders:pw@default')));
        self::assertSame('teneo+api://tlsrelay.teneo.be', (string) $this->factory()->create(Dsn::fromString('teneo+api://orders:pw@default')));
    }

    public function testSmtpScheme(): void
    {
        $t = $this->factory()->create(Dsn::fromString('teneo+smtp://orders:pw@default'));

        self::assertInstanceOf(TeneoSmtpTransport::class, $t);
        self::assertSame('smtp://tlsrelay.teneo.be:587', (string) $t);
    }

    public function testHostAndPortOverride(): void
    {
        self::assertSame('teneo+api://relay.example:8443', (string) $this->factory()->create(Dsn::fromString('teneo+api://orders:pw@relay.example:8443')));
        self::assertSame('smtp://relay.example:2525', (string) $this->factory()->create(Dsn::fromString('teneo+smtp://orders:pw@relay.example:2525')));
    }

    public function testWorksThroughSymfonyTransportWithUrlEncodedLogin(): void
    {
        // the form Mautic writes: the @ of the login encoded
        $transport = new Transport([$this->factory()]);

        self::assertInstanceOf(TeneoApiTransport::class, $transport->fromString('teneo+api://mailclass-orders%40tlsrelay.teneo.be:p%40ss@default'));
    }

    public function testMissingPasswordOrUserIsAnIncompleteDsn(): void
    {
        foreach (['teneo+api://orders@default', 'teneo+api://default'] as $dsn) {
            try {
                $this->factory()->create(Dsn::fromString($dsn));
                self::fail($dsn);
            } catch (IncompleteDsnException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testALoginFromWhichNoMailClassCanBeReadIsAnIncompleteDsn(): void
    {
        $this->expectException(IncompleteDsnException::class);
        $this->factory()->create(Dsn::fromString('teneo+api://someone%40example.com:pw@default'));
    }

    public function testUnsupportedScheme(): void
    {
        $this->expectException(UnsupportedSchemeException::class);
        $this->factory()->create(Dsn::fromString('mailgun://a:b@default'));
    }

    public function testTestOptionsOnlyWorkOnLoopback(): void
    {
        self::assertSame('teneo+api://127.0.0.1:8090', (string) $this->factory()->create(Dsn::fromString('teneo+api://orders:pw@127.0.0.1:8090?scheme=http')));
        self::assertInstanceOf(TeneoSmtpTransport::class, $this->factory()->create(Dsn::fromString('teneo+smtp://orders:pw@localhost:2525?require_tls=0')));

        foreach (['teneo+api://orders:pw@default?scheme=http', 'teneo+api://orders:pw@tlsrelay.teneo.be?scheme=http', 'teneo+smtp://orders:pw@default?require_tls=0', 'teneo+smtp://orders:pw@relay.example?require_tls=false'] as $dsn) {
            try {
                $this->factory()->create(Dsn::fromString($dsn));
                self::fail('Accepted: '.$dsn);
            } catch (IncompleteDsnException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testCredentials(): void
    {
        $short = TeneoCredentials::fromDsnParts('orders', 'pw');
        self::assertSame('mailclass-orders@tlsrelay.teneo.be', $short->login);
        self::assertSame('orders', $short->mailClass);

        $full = TeneoCredentials::fromDsnParts('MailClass-Orders_2@tlsrelay.teneo.be', 'pw');
        self::assertSame('MailClass-Orders_2@tlsrelay.teneo.be', $full->login);
        self::assertSame('Orders_2', $full->mailClass);

        $override = TeneoCredentials::fromDsnParts('someone@example.com', 'pw', 'orders');
        self::assertSame('someone@example.com', $override->login);
        self::assertSame('orders', $override->mailClass);
    }

    public function testCredentialsRefuseNonsense(): void
    {
        foreach ([['', 'pw'], ['   ', 'pw'], ['a@b', 'pw'], ['has space', 'pw']] as [$user, $pw]) {
            try {
                TeneoCredentials::fromDsnParts($user, $pw);
                self::fail('Accepted: '.$user);
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
