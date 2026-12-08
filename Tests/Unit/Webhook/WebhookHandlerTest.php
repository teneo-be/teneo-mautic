<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Tests\Unit\Webhook;

use MauticPlugin\TeneoMailerBundle\Webhook\FailureRecorderInterface;
use MauticPlugin\TeneoMailerBundle\Webhook\LinkHint;
use MauticPlugin\TeneoMailerBundle\Webhook\SignatureVerifier;
use MauticPlugin\TeneoMailerBundle\Webhook\WebhookHandler;
use PHPUnit\Framework\TestCase;

final class WebhookHandlerTest extends TestCase
{
    private const NOW = 1796000000;

    /** @var array<int, array{0: string, 1: LinkHint, 2: string, 3: string}> */
    private array $calls = [];
    private bool $found  = true;
    private bool $throw  = false;

    private function recorder(): FailureRecorderInterface
    {
        $test = $this;

        return new class($test) implements FailureRecorderInterface {
            public function __construct(private WebhookHandlerTest $t)
            {
            }

            public function hardBounce(LinkHint $hint, string $reason, string $eventId): bool
            {
                return $this->t->record('hard', $hint, $reason, $eventId);
            }

            public function softBounce(LinkHint $hint, string $reason, string $eventId): bool
            {
                return $this->t->record('soft', $hint, $reason, $eventId);
            }

            public function complaint(LinkHint $hint, string $reason, string $eventId): bool
            {
                return $this->t->record('complaint', $hint, $reason, $eventId);
            }
        };
    }

    public function record(string $kind, LinkHint $hint, string $reason, string $eventId): bool
    {
        if ($this->throw) {
            throw new \RuntimeException('database is down');
        }
        $this->calls[] = [$kind, $hint, $reason, $eventId];

        return $this->found;
    }

    /**
     * @param string[] $secrets
     */
    private function handle(string $body, ?string $signature = null, array $secrets = [Fixtures::SECRET], int $ts = self::NOW)
    {
        $headers = [
            'webhook-id'        => 'bat_01JDK8Z7Q4M9A1B2C3D4E5F6G7',
            'webhook-timestamp' => (string) $ts,
            'webhook-signature' => $signature ?? SignatureVerifier::sign(Fixtures::SECRET, 'bat_01JDK8Z7Q4M9A1B2C3D4E5F6G7', $ts, $body),
        ];

        return (new WebhookHandler($this->recorder()))->handle($body, $headers, $secrets, self::NOW);
    }

    public function testRoutesEachEventTypeToTheRightAction(): void
    {
        $body   = Fixtures::batch([Fixtures::hardBounce('e1'), Fixtures::softBounce('e2'), Fixtures::expired('e3'), Fixtures::complaint('e4'), Fixtures::delivered('e5')]);
        $result = $this->handle($body);

        self::assertSame(200, $result->status);
        self::assertSame(['hard', 'soft', 'soft', 'complaint'], array_column($this->calls, 0));
        self::assertSame(['e1', 'e2', 'e3', 'e4'], array_column($this->calls, 3));
        self::assertSame(['ok' => true, 'events' => 5, 'linked' => 4, 'unlinked' => 0, 'ignored' => 1], json_decode($result->body, true));
    }

    public function testPassesTheHintToMautic(): void
    {
        $this->handle(Fixtures::batch([Fixtures::hardBounce('e1')]));

        [, $hint, $reason] = $this->calls[0];
        self::assertSame(Fixtures::HASH, $hint->hashId);
        self::assertSame(12, $hint->emailId);
        self::assertSame('anna@example.net', $hint->address);
        self::assertStringContainsString('bad-mailbox', $reason);
    }

    public function testAnUnlinkableEventIsAcknowledgedNotRetried(): void
    {
        $this->found = false;
        $result      = $this->handle(Fixtures::batch([Fixtures::complaint('e1', null, null)]));

        self::assertSame(200, $result->status);
        self::assertSame(1, json_decode($result->body, true)['unlinked']);
    }

    public function testAnUnsignedOrWronglySignedRequestChangesNothing(): void
    {
        $body = Fixtures::batch([Fixtures::hardBounce()]);

        self::assertSame(401, $this->handle($body, 'v1,AAAAAAAA')->status);
        self::assertSame(401, $this->handle($body, SignatureVerifier::sign(Fixtures::OLD_SECRET, 'bat_01JDK8Z7Q4M9A1B2C3D4E5F6G7', self::NOW, $body))->status);
        self::assertSame(401, $this->handle($body, null, [Fixtures::SECRET], self::NOW - 600)->status);
        self::assertSame([], $this->calls);
    }

    public function testNoSecretMeansTryAgainLater(): void
    {
        $result = $this->handle(Fixtures::batch([Fixtures::hardBounce()]), null, []);

        self::assertSame(503, $result->status);
        self::assertSame([], $this->calls);
    }

    public function testASignedBodyThatIsNotABatchIs400(): void
    {
        self::assertSame(400, $this->handle('{"hello":"world"}')->status);
    }

    public function testATestEventIsAcknowledged(): void
    {
        $body   = Fixtures::batch([['id' => 'evt_t', 'type' => 'webhook.test', 'timestamp' => '2026-12-02T16:19:41Z', 'data' => ['endpoint_id' => 'we_1']]]);
        $result = $this->handle($body);

        self::assertSame(200, $result->status);
        self::assertSame([], $this->calls);
    }

    public function testWhenMauticCannotSaveTeneoIsToldToRetry(): void
    {
        $this->throw = true;
        $result      = $this->handle(Fixtures::batch([Fixtures::hardBounce()]));

        self::assertSame(503, $result->status);
    }

    public function testBodyIsVerifiedByteForByte(): void
    {
        $body = Fixtures::batch([Fixtures::hardBounce()]);
        $sig  = SignatureVerifier::sign(Fixtures::SECRET, 'bat_01JDK8Z7Q4M9A1B2C3D4E5F6G7', self::NOW, $body);

        // same JSON, different bytes
        $pretty = json_encode(json_decode($body), JSON_PRETTY_PRINT);
        self::assertSame(401, $this->handle($pretty, $sig)->status);
    }
}
