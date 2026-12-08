<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Tests\Unit\Mailer;

use MauticPlugin\TeneoMailerBundle\Mailer\Message\MessageAnnotator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * Stands in for Mautic's MauticMessage: the annotator only needs getLeadIdHash() and getMetadata().
 */
final class FakeMauticMessage extends Email
{
    public ?string $leadIdHash = null;
    /** @var array<string, array<string, mixed>> */
    public array $metadata = [];

    public function getLeadIdHash(): ?string
    {
        return $this->leadIdHash;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getMetadata(): array
    {
        return $this->metadata;
    }
}

final class MessageAnnotatorTest extends TestCase
{
    private const HASH = '6753a1b2c3d4e50123456789';

    private function message(?string $hash = self::HASH, array $meta = []): FakeMauticMessage
    {
        $m = new FakeMauticMessage();
        $m->from('News <news@example.com>')->to('anna@example.net')->subject('Hello')->text('Hi');
        $m->leadIdHash = $hash;
        $m->metadata   = $meta;

        return $m;
    }

    private function header(Email $m, string $name): ?string
    {
        return $m->getHeaders()->has($name) ? $m->getHeaders()->get($name)->getBodyAsString() : null;
    }

    public function testAddsTagMetadataAndMessageId(): void
    {
        $out = MessageAnnotator::annotate($this->message(self::HASH, ['anna@example.net' => ['hashId' => self::HASH, 'emailId' => 12, 'leadId' => 99]]));

        self::assertSame('mautic,mautic-email-12', $this->header($out, 'X-Tag'));
        self::assertSame('{"mh":"'.self::HASH.'","me":12}', $this->header($out, 'X-Metadata'));
        self::assertSame('<mtc-'.self::HASH.'@example.com>', $this->header($out, 'Message-ID'));
    }

    public function testMetadataIsValidJsonUnderTheLimit(): void
    {
        $out  = MessageAnnotator::annotate($this->message(self::HASH, ['anna@example.net' => ['emailId' => 12]]));
        $json = $this->header($out, 'X-Metadata');

        self::assertLessThan(1000, strlen($json));
        self::assertSame(['mh' => self::HASH, 'me' => 12], json_decode($json, true));
    }

    public function testWithoutHashOnlyTheTagIsAdded(): void
    {
        // a test mail or a system mail: no contact to link to
        $out = MessageAnnotator::annotate($this->message(null));

        self::assertSame('mautic', $this->header($out, 'X-Tag'));
        self::assertNull($this->header($out, 'X-Metadata'));
        self::assertNull($this->header($out, 'Message-ID'));
    }

    public function testHashFromMetadataWhenThereIsNoLeadIdHash(): void
    {
        $out = MessageAnnotator::annotate($this->message(null, ['anna@example.net' => ['hashId' => self::HASH]]));

        self::assertStringContainsString(self::HASH, $this->header($out, 'X-Metadata'));
    }

    public function testEmailIdFromTheXEmailIdHeader(): void
    {
        $m = $this->message();
        $m->getHeaders()->addTextHeader('X-EMAIL-ID', '34');
        $out = MessageAnnotator::annotate($m);

        self::assertSame('{"mh":"'.self::HASH.'","me":34}', $this->header($out, 'X-Metadata'));
    }

    public function testNeverOverwritesHeadersTheSenderSet(): void
    {
        $m = $this->message();
        $m->getHeaders()->addTextHeader('X-Tag', 'mine');
        $m->getHeaders()->addTextHeader('X-Metadata', '{"own":1}');
        $m->getHeaders()->addIdHeader('Message-ID', 'own-id@example.com');
        $out = MessageAnnotator::annotate($m);

        self::assertSame('mine', $this->header($out, 'X-Tag'));
        self::assertSame('{"own":1}', $this->header($out, 'X-Metadata'));
        self::assertSame('<own-id@example.com>', $this->header($out, 'Message-ID'));
    }

    public function testDoesNotChangeTheOriginalMessage(): void
    {
        // Mautic reuses its message object for the next contact
        $m = $this->message();
        MessageAnnotator::annotate($m);

        self::assertFalse($m->getHeaders()->has('X-Tag'));
        self::assertFalse($m->getHeaders()->has('X-Metadata'));
        self::assertFalse($m->getHeaders()->has('Message-ID'));
    }

    public function testRefusesToTrustAnOddHash(): void
    {
        $out = MessageAnnotator::annotate($this->message('abc"; evil'));

        self::assertNull($this->header($out, 'X-Metadata'));
        self::assertNull($this->header($out, 'Message-ID'));
    }

    public function testPlainSymfonyEmailGetsOnlyATag(): void
    {
        $m = (new Email())->from('a@example.com')->to('b@example.net')->text('x');
        $out = MessageAnnotator::annotate($m);

        self::assertSame('mautic', $this->header($out, 'X-Tag'));
        self::assertNull($this->header($out, 'X-Metadata'));
    }

    public function testRawMessagesPassThrough(): void
    {
        $raw = new RawMessage('From: a@example.com');

        self::assertSame($raw, MessageAnnotator::annotate($raw));
    }

    public function testMessageIdSurvivesRendering(): void
    {
        $out = MessageAnnotator::annotate($this->message());

        self::assertStringContainsString('Message-ID: <mtc-'.self::HASH.'@example.com>', $out->toString());
        self::assertStringContainsString('X-Metadata: {"mh":"'.self::HASH.'"}', $out->toString());
    }
}
