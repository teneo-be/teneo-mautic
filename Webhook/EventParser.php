<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Webhook;

/**
 * Reads the envelope {id, version, account, sent_at, events[]} of a Teneo webhook.
 *
 * The relay account of an event is data.message.relay_account. The envelope field "account" names the Teneo customer,
 * not a relay account, and is not used. A complaint carries no relay account.
 */
final class EventParser
{
    public const MAX_EVENTS = 100;

    /**
     * @return TeneoEvent[]
     *
     * @throws \InvalidArgumentException when the body is not a Teneo envelope
     */
    public static function parse(string $rawBody): array
    {
        $envelope = json_decode($rawBody, true);
        if (!is_array($envelope) || !isset($envelope['events']) || !is_array($envelope['events'])) {
            throw new \InvalidArgumentException('The body is not a Teneo webhook batch.');
        }
        if (count($envelope['events']) > self::MAX_EVENTS) {
            throw new \InvalidArgumentException('The batch holds more than '.self::MAX_EVENTS.' events.');
        }

        $events = [];
        foreach ($envelope['events'] as $event) {
            if (!is_array($event) || !is_string($event['id'] ?? null) || !is_string($event['type'] ?? null)) {
                throw new \InvalidArgumentException('An event has no id or type.');
            }
            $data    = is_array($event['data'] ?? null) ? $event['data'] : [];
            $message = is_array($data['message'] ?? null) ? $data['message'] : [];
            $headers = is_array($message['headers'] ?? null) ? $message['headers'] : [];

            $metadata = null;
            if (is_string($headers['X-Metadata'] ?? null)) {
                $decoded  = json_decode($headers['X-Metadata'], true);
                $metadata = is_array($decoded) ? $decoded : null;
            }

            $bounce    = is_array($data['bounce'] ?? null) ? $data['bounce'] : [];
            $delivery  = is_array($data['delivery'] ?? null) ? $data['delivery'] : [];
            $complaint = is_array($data['complaint'] ?? null) ? $data['complaint'] : [];

            $events[] = new TeneoEvent(
                $event['id'],
                $event['type'],
                LinkHint::from(
                    $metadata,
                    is_string($message['message_id'] ?? null) ? $message['message_id'] : null,
                    is_string($message['to'] ?? null) ? $message['to'] : null,
                ),
                array_key_exists('suppress', $bounce) ? (bool) $bounce['suppress'] : null,
                is_string($bounce['category'] ?? null) ? $bounce['category'] : null,
                is_string($delivery['smtp_response'] ?? null) ? $delivery['smtp_response'] : null,
                is_string($complaint['feedback_type'] ?? null) ? $complaint['feedback_type'] : null,
                is_string($message['relay_account'] ?? null) && '' !== trim($message['relay_account']) ? trim($message['relay_account']) : null,
            );
        }

        return $events;
    }
}
