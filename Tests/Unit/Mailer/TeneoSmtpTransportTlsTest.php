<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Tests\Unit\Mailer;

use MauticPlugin\TeneoMailerBundle\Mailer\TeneoCredentials;
use MauticPlugin\TeneoMailerBundle\Mailer\Transport\TeneoSmtpTransport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;

/**
 * Talks to a throw-away SMTP server on 127.0.0.1 (Tests/Support/smtp_server.php). Nothing leaves the machine.
 */
final class TeneoSmtpTransportTlsTest extends TestCase
{
    private const PASSWORD = 'SuperSecretRelayPassword';

    /** @var resource|null */
    private $process;
    private string $logFile = '';

    protected function setUp(): void
    {
        if (!extension_loaded('openssl')) {
            self::markTestSkipped('The openssl extension is needed.');
        }
        $this->logFile = tempnam(sys_get_temp_dir(), 'smtp');
        file_put_contents($this->logFile, '');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        @unlink($this->logFile);
    }

    private function startServer(string $mode): int
    {
        $this->process = proc_open(
            [PHP_BINARY, __DIR__.'/../../Support/smtp_server.php', $mode, $this->logFile],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($this->process);
        stream_set_timeout($pipes[1], 10);
        $port = (int) trim((string) fgets($pipes[1]));
        self::assertGreaterThan(0, $port, 'the test SMTP server did not start');

        return $port;
    }

    private function transport(int $port): TeneoSmtpTransport
    {
        $transport = new TeneoSmtpTransport(TeneoCredentials::fromDsnParts('orders', self::PASSWORD), '127.0.0.1', $port);
        // the test server has a self-signed certificate
        $transport->getStream()->setStreamOptions(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]]);

        return $transport;
    }

    private function mail(): Email
    {
        return (new Email())->from('news@example.com')->to('anna@example.net')->subject('Hello')->text('Hi');
    }

    private function log(): string
    {
        return (string) file_get_contents($this->logFile);
    }

    public function testLogsInOnlyAfterTheConnectionIsEncrypted(): void
    {
        $transport = $this->transport($this->startServer('starttls'));
        $transport->send($this->mail());

        $log = $this->log();
        self::assertStringContainsString('[clear] STARTTLS', $log);
        self::assertStringContainsString('[tls] AUTH', $log);
        self::assertStringNotContainsString('[clear] AUTH', $log);
    }

    public function testStopsBeforeAuthWhenTheServerDoesNotOfferStartTls(): void
    {
        $transport = $this->transport($this->startServer('plain'));

        try {
            $transport->send($this->mail());
            self::fail('The send went through on a connection that is not encrypted.');
        } catch (TransportException $e) {
            self::assertStringContainsString('not encrypted', $e->getMessage());
            self::assertStringContainsString('teneo+api', $e->getMessage());
        }

        $log = $this->log();
        self::assertStringNotContainsString('AUTH', $log, 'AUTH must never be sent in clear');
        self::assertStringNotContainsString(base64_encode(self::PASSWORD), $log);
        self::assertStringNotContainsString(base64_encode('mailclass-orders@tlsrelay.teneo.be'), $log);
    }

    public function testAnOpenServerThatAcceptsClearAuthIsOnlyReachedWhenEncryptionIsSwitchedOffOnPurpose(): void
    {
        // the factory allows this only for 127.0.0.1 (see TeneoTransportFactoryTest); here the transport is told directly
        $transport = new TeneoSmtpTransport(TeneoCredentials::fromDsnParts('orders', self::PASSWORD), '127.0.0.1', $this->startServer('plain'), null, null, false);
        $transport->send($this->mail());

        self::assertStringContainsString('[clear] AUTH', $this->log());
    }
}
