<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Tests\Unit\Webhook;

/**
 * Teneo webhook bodies built from the documented format (teneo-openapi.yaml). Documentation values only.
 */
final class Fixtures
{
    public const SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw9XUb7x1c5mU=';
    public const OLD_SECRET = 'whsec_dGhpcyBpcyBhbiBvbGQgc2VjcmV0IGZvciB0ZXN0cw==';
    public const HASH = '6753a1b2c3d4e50123456789';
    public const ACCOUNT = 'acme-app';

    /**
     * @param array<int, array<string, mixed>> $events
     */
    public static function batch(array $events): string
    {
        return json_encode([
            'id'      => 'bat_01JDK8Z7Q4M9A1B2C3D4E5F6G7',
            'version' => '2026-11-01',
            'account' => 'ACME',
            'sent_at' => '2026-12-02T16:20:00Z',
            'events'  => $events,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string, mixed> $extra merged into data
     *
     * @return array<string, mixed>
     */
    public static function event(string $type, string $id, ?string $to, string|null $metadata, ?string $messageId = '<x@example.com>', array $extra = [], ?string $relayAccount = self::ACCOUNT): array
    {
        $headers = ['X-Tag' => 'mautic'];
        if (null !== $metadata) {
            $headers['X-Metadata'] = $metadata;
        }
        $message = ['message_id' => $messageId, 'headers' => $headers];
        if (null !== $relayAccount) {
            $message = ['message_id' => $messageId, 'relay_account' => $relayAccount, 'mail_class' => $relayAccount, 'headers' => $headers];
        }
        if (null !== $to) {
            $message['from'] = 'news@example.com';
            $message['to']   = $to;
        }

        return [
            'id'        => $id,
            'type'      => $type,
            'timestamp' => '2026-12-02T16:19:41Z',
            'data'      => ['message' => $message] + $extra,
        ];
    }

    public static function hardBounce(string $id = 'evt_01', ?string $metadata = '{"mh":"'.self::HASH.'","me":12}'): array
    {
        return self::event('message.bounced', $id, 'anna@example.net', $metadata, '<mtc-'.self::HASH.'@example.com>', [
            'delivery' => ['smtp_response' => '550 5.1.1 <anna@example.net>: Recipient address rejected: User unknown', 'smtp_code' => 550, 'enhanced_code' => '5.1.1'],
            'bounce'   => ['category' => 'bad-mailbox', 'permanent' => true, 'suppress' => true],
        ]);
    }

    public static function hardBounceOf(string $account, string $id = 'evt_x1'): array
    {
        $event = self::hardBounce($id);
        $event['data']['message']['relay_account'] = $account;
        $event['data']['message']['mail_class']    = $account;

        return $event;
    }

    public static function softBounce(string $id = 'evt_02'): array
    {
        return self::event('message.bounced', $id, 'anna@example.net', '{"mh":"'.self::HASH.'"}', '<mtc-'.self::HASH.'@example.com>', [
            'delivery' => ['smtp_response' => '552 5.2.2 Mailbox full', 'smtp_code' => 552, 'enhanced_code' => '5.2.2'],
            'bounce'   => ['category' => 'mailbox-full', 'permanent' => true, 'suppress' => false],
        ]);
    }

    public static function expired(string $id = 'evt_03'): array
    {
        return self::event('message.expired', $id, 'anna@example.net', '{"mh":"'.self::HASH.'"}', '<mtc-'.self::HASH.'@example.com>', [
            'delivery' => ['smtp_response' => '421 4.7.0 Try again later', 'smtp_code' => 421, 'enhanced_code' => '4.7.0'],
            'bounce'   => ['category' => 'timeout', 'permanent' => false, 'suppress' => false],
        ]);
    }

    public static function complaint(string $id = 'evt_04', ?string $metadata = '{"mh":"'.self::HASH.'","me":12}', ?string $messageId = '<mtc-'.self::HASH.'@example.com>'): array
    {
        // a complaint carries no relay account and no recipient address
        return self::event('message.complained', $id, null, $metadata, $messageId, [
            'complaint' => ['source' => 'Hotmail FBL', 'feedback_type' => 'abuse', 'reported_at' => '2026-12-02T16:19:41Z', 'recipient_domain' => 'example.net'],
        ], null);
    }

    public static function delivered(string $id = 'evt_05'): array
    {
        return self::event('message.delivered', $id, 'anna@example.net', '{"mh":"'.self::HASH.'"}', '<mtc-'.self::HASH.'@example.com>', [
            'delivery' => ['smtp_response' => '250 2.0.0 OK', 'smtp_code' => 250, 'enhanced_code' => '2.0.0'],
        ]);
    }
}
