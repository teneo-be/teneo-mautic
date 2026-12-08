<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Tests\Unit\Webhook;

use MauticPlugin\TeneoMailerBundle\Webhook\SignatureVerifier;
use PHPUnit\Framework\TestCase;

final class SignatureVerifierTest extends TestCase
{
    private const NOW = 1796000000;
    private const BODY = '{"id":"bat_1","events":[]}';

    private function sig(string $secret = Fixtures::SECRET, string $id = 'bat_1', int $ts = self::NOW, string $body = self::BODY): string
    {
        return SignatureVerifier::sign($secret, $id, $ts, $body);
    }

    public function testAcceptsAValidSignature(): void
    {
        self::assertSame(SignatureVerifier::OK, SignatureVerifier::verify(self::BODY, 'bat_1', (string) self::NOW, $this->sig(), [Fixtures::SECRET], self::NOW));
    }

    public function testMatchesTheDocumentedAlgorithm(): void
    {
        // HMAC-SHA256 over "<id>.<timestamp>.<body>" with the base64-decoded part of the secret, "v1," in front
        $key      = base64_decode(substr(Fixtures::SECRET, 6), true);
        $expected = 'v1,'.base64_encode(hash_hmac('sha256', 'bat_1.'.self::NOW.'.'.self::BODY, $key, true));
        self::assertSame($expected, $this->sig());
    }

    public function testAcceptsWhenOnlyOneOfTwoSignaturesMatches(): void
    {
        // 24 hours after a secret is replaced Teneo signs with the new and the old secret
        $header = $this->sig(Fixtures::OLD_SECRET).' '.$this->sig(Fixtures::SECRET);
        self::assertSame(SignatureVerifier::OK, SignatureVerifier::verify(self::BODY, 'bat_1', (string) self::NOW, $header, [Fixtures::SECRET], self::NOW));
        // we only know the old one: still fine
        self::assertSame(SignatureVerifier::OK, SignatureVerifier::verify(self::BODY, 'bat_1', (string) self::NOW, $header, [Fixtures::OLD_SECRET], self::NOW));
    }

    public function testAcceptsAnyOfSeveralConfiguredSecrets(): void
    {
        self::assertSame(SignatureVerifier::OK, SignatureVerifier::verify(self::BODY, 'bat_1', (string) self::NOW, $this->sig(Fixtures::OLD_SECRET), [Fixtures::SECRET, Fixtures::OLD_SECRET], self::NOW));
    }

    public function testRefusesAWrongSecret(): void
    {
        self::assertSame(SignatureVerifier::MISMATCH, SignatureVerifier::verify(self::BODY, 'bat_1', (string) self::NOW, $this->sig(Fixtures::OLD_SECRET), [Fixtures::SECRET], self::NOW));
    }

    public function testRefusesAChangedBodyIdOrTimestamp(): void
    {
        $header = $this->sig();
        self::assertSame(SignatureVerifier::MISMATCH, SignatureVerifier::verify(self::BODY.' ', 'bat_1', (string) self::NOW, $header, [Fixtures::SECRET], self::NOW));
        self::assertSame(SignatureVerifier::MISMATCH, SignatureVerifier::verify(self::BODY, 'bat_2', (string) self::NOW, $header, [Fixtures::SECRET], self::NOW));
        self::assertSame(SignatureVerifier::MISMATCH, SignatureVerifier::verify(self::BODY, 'bat_1', (string) (self::NOW + 1), $header, [Fixtures::SECRET], self::NOW));
    }

    public function testTimestampTolerance(): void
    {
        $ok = static fn (int $skew): string => SignatureVerifier::verify(self::BODY, 'bat_1', (string) (self::NOW + $skew), SignatureVerifier::sign(Fixtures::SECRET, 'bat_1', self::NOW + $skew, self::BODY), [Fixtures::SECRET], self::NOW);
        self::assertSame(SignatureVerifier::OK, $ok(299));
        self::assertSame(SignatureVerifier::OK, $ok(-299));
        self::assertSame(SignatureVerifier::OK, $ok(300));
        self::assertSame(SignatureVerifier::STALE, $ok(301));
        self::assertSame(SignatureVerifier::STALE, $ok(-301));
    }

    public function testMalformedInput(): void
    {
        $verify = static fn (string $id, string $ts, string $sig): string => SignatureVerifier::verify(self::BODY, $id, $ts, $sig, [Fixtures::SECRET], self::NOW);
        self::assertSame(SignatureVerifier::MALFORMED, $verify('', (string) self::NOW, 'v1,abc'));
        self::assertSame(SignatureVerifier::MALFORMED, $verify('bat_1', '', 'v1,abc'));
        self::assertSame(SignatureVerifier::MALFORMED, $verify('bat_1', 'yesterday', 'v1,abc'));
        self::assertSame(SignatureVerifier::MALFORMED, $verify('bat_1', (string) self::NOW, ''));
        self::assertSame(SignatureVerifier::MALFORMED, $verify('bat_1', (string) self::NOW, '   '));
    }

    public function testGarbageSignatureEntriesDoNotMatch(): void
    {
        self::assertSame(SignatureVerifier::MISMATCH, SignatureVerifier::verify(self::BODY, 'bat_1', (string) self::NOW, 'v1,AAAA v2,BBBB nonsense', [Fixtures::SECRET], self::NOW));
    }

    public function testNoUsableSecret(): void
    {
        $header = $this->sig();
        self::assertSame(SignatureVerifier::NO_SECRET, SignatureVerifier::verify(self::BODY, 'bat_1', (string) self::NOW, $header, [], self::NOW));
        self::assertSame(SignatureVerifier::NO_SECRET, SignatureVerifier::verify(self::BODY, 'bat_1', (string) self::NOW, $header, ['', 'whsec_', 'whsec_not base64 !!'], self::NOW));
    }

    public function testASecretWithoutThePrefixWorksToo(): void
    {
        self::assertSame(SignatureVerifier::OK, SignatureVerifier::verify(self::BODY, 'bat_1', (string) self::NOW, $this->sig(), [substr(Fixtures::SECRET, 6)], self::NOW));
    }
}
