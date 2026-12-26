<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Tests\Unit\Webhook;

use MauticPlugin\TeneoMailerBundle\Webhook\EventMapper;
use MauticPlugin\TeneoMailerBundle\Webhook\EventParser;
use MauticPlugin\TeneoMailerBundle\Webhook\LinkHint;
use PHPUnit\Framework\TestCase;

final class EventParserTest extends TestCase
{
    public function testParsesAHardBounce(): void
    {
        $events = EventParser::parse(Fixtures::batch([Fixtures::hardBounce()]));

        self::assertCount(1, $events);
        $e = $events[0];
        self::assertSame('evt_01', $e->id);
        self::assertSame('message.bounced', $e->type);
        self::assertTrue($e->suppress);
        self::assertSame('bad-mailbox', $e->category);
        self::assertSame(Fixtures::HASH, $e->hint->hashId);
        self::assertSame(12, $e->hint->emailId);
        self::assertSame('anna@example.net', $e->hint->address);
        self::assertSame(EventMapper::HARD_BOUNCE, EventMapper::actionFor($e));
    }

    public function testExposesTheRelayAccountOfDeliveryEvents(): void
    {
        [$bounce, $soft, $expired] = EventParser::parse(Fixtures::batch([Fixtures::hardBounce(), Fixtures::softBounce(), Fixtures::hardBounceOf('other-app')]));

        self::assertSame('acme-app', $bounce->relayAccount);
        self::assertSame('acme-app', $soft->relayAccount);
        self::assertSame('other-app', $expired->relayAccount);
    }

    public function testAComplaintHasNoRelayAccountAndTheEnvelopeAccountIsNotOne(): void
    {
        // the envelope says account ACME (the customer); it must not be taken for a relay account
        [$complaint] = EventParser::parse(Fixtures::batch([Fixtures::complaint()]));

        self::assertNull($complaint->relayAccount);
    }

    public function testAnEmptyRelayAccountIsNone(): void
    {
        $event = Fixtures::hardBounce();
        $event['data']['message']['relay_account'] = '  ';
        [$e] = EventParser::parse(Fixtures::batch([$event]));

        self::assertNull($e->relayAccount);
    }

    public function testSuppressFalseAndExpiredAreSoft(): void
    {
        [$soft, $expired] = EventParser::parse(Fixtures::batch([Fixtures::softBounce(), Fixtures::expired()]));

        self::assertSame(EventMapper::SOFT_BOUNCE, EventMapper::actionFor($soft));
        self::assertSame(EventMapper::SOFT_BOUNCE, EventMapper::actionFor($expired));
    }

    public function testABounceWithoutBounceBlockIsNotHard(): void
    {
        $event = Fixtures::hardBounce();
        unset($event['data']['bounce']);
        [$e] = EventParser::parse(Fixtures::batch([$event]));

        self::assertNull($e->suppress);
        self::assertSame(EventMapper::SOFT_BOUNCE, EventMapper::actionFor($e));
    }

    public function testComplaintHasNoAddressButALinkThroughMetadata(): void
    {
        [$e] = EventParser::parse(Fixtures::batch([Fixtures::complaint()]));

        self::assertNull($e->hint->address);
        self::assertSame(Fixtures::HASH, $e->hint->hashId);
        self::assertSame(EventMapper::COMPLAINT, EventMapper::actionFor($e));
        self::assertSame('abuse', $e->feedbackType);
    }

    public function testComplaintFallsBackToTheMessageId(): void
    {
        // the feedback report kept the Message-ID but not the X- headers
        [$e] = EventParser::parse(Fixtures::batch([Fixtures::complaint('evt_9', null)]));

        self::assertSame(Fixtures::HASH, $e->hint->hashId);
    }

    public function testComplaintWithNothingToLinkOn(): void
    {
        [$e] = EventParser::parse(Fixtures::batch([Fixtures::complaint('evt_9', null, null)]));

        self::assertNull($e->hint->hashId);
        self::assertNull($e->hint->address);
    }

    public function testMetadataThatIsNotJsonIsIgnored(): void
    {
        [$e] = EventParser::parse(Fixtures::batch([Fixtures::complaint('evt_9', '{"mh":"abc', '<random@other.example>')]));

        self::assertNull($e->hint->hashId);
    }

    public function testAHashThatIsNotAHashIsNotTrusted(): void
    {
        self::assertNull(LinkHint::from(['mh' => 'x; DROP TABLE'], null, null)->hashId);
        self::assertNull(LinkHint::from(['mh' => ['a']], null, null)->hashId);
        self::assertNull(LinkHint::from(null, '<mtc-short@example.com>', null)->hashId);
        self::assertSame(Fixtures::HASH, LinkHint::from(null, 'mtc-'.Fixtures::HASH.'@example.com', null)->hashId);
    }

    public function testMetadataBeatsMessageId(): void
    {
        $hint = LinkHint::from(['mh' => 'AAAAAAAAAAAA'], '<mtc-BBBBBBBBBBBB@example.com>', null);

        self::assertSame('AAAAAAAAAAAA', $hint->hashId);
    }

    public function testOtherTypesDoNothing(): void
    {
        $events = EventParser::parse(Fixtures::batch([
            Fixtures::delivered(),
            Fixtures::event('message.dropped', 'evt_6', 'anna@example.net', null, null, ['drop' => ['reason' => 'blocklist']]),
            Fixtures::event('message.opened', 'evt_7', 'anna@example.net', null),
            Fixtures::event('message.clicked', 'evt_8', 'anna@example.net', null),
            ['id' => 'evt_9', 'type' => 'webhook.test', 'timestamp' => '2026-12-02T16:19:41Z', 'data' => ['endpoint_id' => 'we_1']],
            ['id' => 'evt_10', 'type' => 'message.something_new', 'timestamp' => '2026-12-02T16:19:41Z', 'data' => []],
        ]));

        self::assertCount(6, $events);
        foreach ($events as $e) {
            self::assertNull(EventMapper::actionFor($e), $e->type);
        }
    }

    public function testRefusesBodiesThatAreNotABatch(): void
    {
        foreach (['', 'not json', '[]', '{"id":"x"}', '{"events":"nope"}', '{"events":[{"type":"message.bounced"}]}', '{"events":[1]}'] as $body) {
            try {
                EventParser::parse($body);
                self::fail('Accepted: '.$body);
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testRefusesMoreThanAHundredEvents(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        EventParser::parse(Fixtures::batch(array_fill(0, 101, Fixtures::delivered())));
    }

    public function testReasonIsOneShortLine(): void
    {
        [$bounce] = EventParser::parse(Fixtures::batch([Fixtures::hardBounce()]));
        $reason   = EventMapper::reasonFor($bounce);
        self::assertSame('Teneo bounced (bad-mailbox): 550 5.1.1 anna@example.net: Recipient address rejected: User unknown', $reason);

        [$complaint] = EventParser::parse(Fixtures::batch([Fixtures::complaint()]));
        self::assertSame('Teneo complained (abuse)', EventMapper::reasonFor($complaint));

        $long = Fixtures::hardBounce();
        $long['data']['delivery']['smtp_response'] = str_repeat("line\n", 200);
        [$e] = EventParser::parse(Fixtures::batch([$long]));
        self::assertLessThan(300, mb_strlen(EventMapper::reasonFor($e)));
        self::assertStringNotContainsString("\n", EventMapper::reasonFor($e));
    }
}
