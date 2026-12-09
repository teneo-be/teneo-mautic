<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Tests\Unit\Mailer;

use MauticPlugin\TeneoMailerBundle\Mailer\TeneoCredentials;
use MauticPlugin\TeneoMailerBundle\Mailer\Transport\TeneoApiTransport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class TeneoApiTransportTest extends TestCase
{
    private const HASH = '6753a1b2c3d4e50123456789';

    /** @var array<int, array{method: string, url: string, body: array<string, mixed>, headers: array<int, string>}> */
    private array $requests = [];
    /** @var int[] microseconds slept */
    private array $slept = [];

    /**
     * @param array<int, MockResponse|callable> $responses
     */
    private function transport(array $responses, string $login = 'orders'): TeneoApiTransport
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'body' => json_decode($options['body'], true), 'headers' => $options['headers']];
            $next             = array_shift($responses);
            if (null === $next) {
                throw new \LogicException('Unexpected extra request');
            }

            return $next;
        });

        return new TeneoApiTransport(
            TeneoCredentials::fromDsnParts($login, 's3cret'),
            $client,
            null,
            null,
            function (int $us): void {
                $this->slept[] = $us;
            },
        );
    }

    private static function ok(string $id = '<abc@example.com>'): MockResponse
    {
        return new MockResponse(json_encode(['success' => 1, 'message_id' => $id, 'result_reason' => 'success_immediate']), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'text/html']]);
    }

    private static function refused(string $error, string $reason): MockResponse
    {
        return new MockResponse(json_encode(['success' => 0, 'error' => $error, 'result_reason' => $reason]), ['http_code' => 200]);
    }

    private function email(): Email
    {
        return (new Email())->from(new Address('news@example.com', 'News'))->to('anna@example.net')->subject('Hello')->text('Hi')->html('<p>Hi</p>');
    }

    public function testSendsTheWholeMimeMessageWithMailclassAndEnvelope(): void
    {
        $t = $this->transport([self::ok()]);
        $t->send($this->email());

        self::assertCount(1, $this->requests);
        $r = $this->requests[0];
        self::assertSame('POST', $r['method']);
        self::assertSame('https://tlsrelay.teneo.be/api/v1/send.json', $r['url']);
        self::assertSame('mailclass-orders@tlsrelay.teneo.be', $r['body']['username']);
        self::assertSame('s3cret', $r['body']['password']);
        self::assertSame('orders', $r['body']['message']['mailclass']);
        self::assertSame(['anna@example.net'], $r['body']['message']['envelope_recipients']);
        self::assertStringContainsString("Subject: Hello\r\n", $r['body']['message']['mime']);
        self::assertStringContainsString('From: News <news@example.com>', $r['body']['message']['mime']);
        // "mime" excludes the content fields, the relay refuses a mix
        foreach (['html', 'text', 'subject', 'to', 'from_email', 'headers', 'attachments'] as $forbidden) {
            self::assertArrayNotHasKey($forbidden, $r['body']['message']);
        }
        self::assertContains('Content-Type: application/json', $r['headers']);
    }

    public function testEnvelopeCarriesBccButTheMimeHidesIt(): void
    {
        $t = $this->transport([self::ok()]);
        $t->send($this->email()->cc('cc@example.org')->bcc('secret@example.org'));

        $m = $this->requests[0]['body']['message'];
        self::assertEqualsCanonicalizing(['anna@example.net', 'cc@example.org', 'secret@example.org'], $m['envelope_recipients']);
        self::assertStringNotContainsString('secret@example.org', $m['mime']);
        self::assertStringNotContainsString('Bcc:', $m['mime']);
    }

    public function testAnExplicitEnvelopeDecidesWhoReceives(): void
    {
        $t = $this->transport([self::ok()]);
        $t->send($this->email(), new Envelope(new Address('bounce@example.com'), [new Address('other@example.net')]));

        self::assertSame(['other@example.net'], $this->requests[0]['body']['message']['envelope_recipients']);
    }

    public function testReturnPathIsTheEnvelopeSender(): void
    {
        $t = $this->transport([self::ok()]);
        $t->send($this->email());

        self::assertSame('news@example.com', $this->requests[0]['body']['message']['return_path']);
    }

    public function testSenderHeaderWinsOverFromForReturnPath(): void
    {
        $t = $this->transport([self::ok()]);
        $t->send($this->email()->sender('bounce@example.com'));

        self::assertSame('bounce@example.com', $this->requests[0]['body']['message']['return_path']);
    }

    public function testAnExplicitEnvelopeSenderIsTheReturnPath(): void
    {
        $t = $this->transport([self::ok()]);
        $t->send($this->email(), new Envelope(new Address('bounce@example.com'), [new Address('other@example.net')]));

        self::assertSame('bounce@example.com', $this->requests[0]['body']['message']['return_path']);
    }

    public function testMessageIdIsTheIdempotenceKey(): void
    {
        $m = $this->email();
        $m->getHeaders()->addIdHeader('Message-ID', 'mtc-'.self::HASH.'@example.com');
        $this->transport([self::ok()])->send($m);

        $sent = $this->requests[0]['body']['message'];
        self::assertSame('mtc-'.self::HASH.'@example.com', $sent['idempotence_key']);
        self::assertStringContainsString('Message-ID: <mtc-'.self::HASH.'@example.com>', $sent['mime']);
    }

    public function testAMessageWithoutIdGetsOneAndTheKeyMatchesIt(): void
    {
        $this->transport([self::ok()])->send($this->email());

        $sent = $this->requests[0]['body']['message'];
        self::assertNotEmpty($sent['idempotence_key']);
        self::assertStringContainsString('Message-ID: <'.$sent['idempotence_key'].'>', $sent['mime']);
    }

    public function testMessageIdOfFoldedAndMissingHeaders(): void
    {
        self::assertSame('a@b', TeneoApiTransport::messageIdOf("Subject: x\r\nMessage-ID:\r\n <a@b>\r\n\r\nbody"));
        self::assertNull(TeneoApiTransport::messageIdOf("Subject: x\r\n\r\nMessage-ID: <in-body@x>"));
    }

    public function testTheMessageIdOfTheRelayIsKept(): void
    {
        $sent = $this->transport([self::ok('<relay-id@example.com>')])->send($this->email());

        self::assertSame('<relay-id@example.com>', $sent->getMessageId());
    }

    public function testAMauticStyleMessageGetsItsMetadataOnTheWire(): void
    {
        $m = new FakeMauticMessage();
        $m->from('news@example.com')->to('anna@example.net')->subject('Hello')->text('Hi');
        $m->leadIdHash = self::HASH;
        $m->metadata   = ['anna@example.net' => ['hashId' => self::HASH, 'emailId' => 12]];
        $this->transport([self::ok()])->send($m);

        $mime = $this->requests[0]['body']['message']['mime'];
        self::assertStringContainsString('X-Metadata: {"mh":"'.self::HASH.'","me":12}', $mime);
        self::assertStringContainsString('X-Tag: mautic,mautic-email-12', $mime);
        self::assertSame('mtc-'.self::HASH.'@example.com', $this->requests[0]['body']['message']['idempotence_key']);
    }

    public function testARefusalThrowsWithTheReason(): void
    {
        $t = $this->transport([self::refused('invalid recipient address', 'message_validation_error')]);

        try {
            $t->send($this->email());
            self::fail('No exception');
        } catch (HttpTransportException $e) {
            self::assertStringContainsString('invalid recipient address', $e->getMessage());
            self::assertStringContainsString('message_validation_error', $e->getMessage());
        }
        self::assertCount(1, $this->requests, 'a validation error is not retried');
    }

    public function testWrongPasswordIsNotRetried(): void
    {
        $t = $this->transport([self::refused('incorrect username/password', 'request_error')]);

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('incorrect username/password');
        try {
            $t->send($this->email());
        } finally {
            self::assertCount(1, $this->requests);
            // the password never appears in the message
        }
    }

    public function testThrottledAndInternalErrorsAreRetriedWithTheSameKey(): void
    {
        $t = $this->transport([
            self::refused('busy', 'aborted_after_throttled'),
            self::refused('oops', 'internal_error'),
            self::ok(),
        ]);
        $t->send($this->email());

        self::assertCount(3, $this->requests);
        self::assertSame($this->requests[0]['body'], $this->requests[1]['body']);
        self::assertSame($this->requests[0]['body'], $this->requests[2]['body']);
        self::assertSame([300000, 1200000], $this->slept);
    }

    public function testGivesUpAfterThreeAttempts(): void
    {
        $t = $this->transport([self::refused('busy', 'aborted_after_throttled'), self::refused('busy', 'aborted_after_throttled'), self::refused('busy', 'aborted_after_throttled')]);

        $this->expectException(HttpTransportException::class);
        try {
            $t->send($this->email());
        } finally {
            self::assertCount(3, $this->requests);
        }
    }

    public function testDuplicateCountsAsSent(): void
    {
        $t = $this->transport([new MockResponse(json_encode(['success' => 0, 'duplicate' => 1, 'result_reason' => 'duplicate']), ['http_code' => 200])]);

        self::assertNotNull($t->send($this->email()));
    }

    public function testServerErrorIsRetriedThenSucceeds(): void
    {
        $t = $this->transport([new MockResponse('Bad gateway', ['http_code' => 502]), self::ok()]);
        $t->send($this->email());

        self::assertCount(2, $this->requests);
    }

    public function testPersistentServerErrorThrows(): void
    {
        $t = $this->transport([new MockResponse('x', ['http_code' => 503]), new MockResponse('x', ['http_code' => 503]), new MockResponse('x', ['http_code' => 503])]);

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('HTTP 503');
        $t->send($this->email());
    }

    public function testAnAnswerThatIsNotJsonThrows(): void
    {
        $t = $this->transport([new MockResponse('<html>maintenance</html>', ['http_code' => 200])]);

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('not a send result');
        $t->send($this->email());
    }

    public function testNetworkFailureIsRetriedThenThrows(): void
    {
        $fail = static fn (): MockResponse => new MockResponse('', ['error' => 'connection refused']);
        $t    = $this->transport([$fail(), $fail(), $fail()]);

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Could not reach the Teneo relay');
        try {
            $t->send($this->email());
        } finally {
            self::assertCount(3, $this->requests);
        }
    }

    public function testHostAndPortCanBeChanged(): void
    {
        $t = $this->transport([self::ok()]);
        $t->setHost('relay.test.example')->setPort(8443);
        $t->send($this->email());

        self::assertSame('https://relay.test.example:8443/api/v1/send.json', $this->requests[0]['url']);
        self::assertSame('teneo+api://relay.test.example:8443', (string) $t);
    }

    public function testDefaultHostWordIsTreatedAsTheRelay(): void
    {
        $t = $this->transport([self::ok()]);
        $t->setHost('default');
        $t->send($this->email());

        self::assertStringStartsWith('https://tlsrelay.teneo.be/', $this->requests[0]['url']);
    }

    public function testAMessageThatIsNotUtf8CannotBeSent(): void
    {
        // a ready-made message with a Latin-1 byte in it: raw bytes cannot go into a JSON string
        $m = new \Symfony\Component\Mime\RawMessage("From: news@example.com\r\nTo: anna@example.net\r\n\r\ncaf\xE9\r\n");
        $t = $this->transport([]);

        $this->expectException(TransportException::class);
        $t->send($m, new Envelope(new Address('news@example.com'), [new Address('anna@example.net')]));
    }
}
