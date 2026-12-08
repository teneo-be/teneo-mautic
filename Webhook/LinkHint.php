<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Webhook;

use MauticPlugin\TeneoMailerBundle\Mailer\Message\MessageAnnotator;

/**
 * What an event tells us about which Mautic contact and e-mail it belongs to.
 */
final class LinkHint
{
    public function __construct(
        public readonly ?string $hashId,
        public readonly ?int $emailId,
        public readonly ?string $address,
    ) {
    }

    /**
     * hashId: X-Metadata first (key "mh"), else the Message-ID the plugin made (mtc-<hashId>@domain).
     *
     * @param array<string, mixed>|null $metadata decoded X-Metadata
     */
    public static function from(?array $metadata, ?string $messageId, ?string $address): self
    {
        $hash = null;
        if (is_array($metadata) && is_string($metadata[MessageAnnotator::META_HASH] ?? null) && 1 === preg_match(MessageAnnotator::HASH_PATTERN, $metadata[MessageAnnotator::META_HASH])) {
            $hash = $metadata[MessageAnnotator::META_HASH];
        }
        if (null === $hash && null !== $messageId && 1 === preg_match('/^<?'.preg_quote(MessageAnnotator::MESSAGE_ID_PREFIX, '/').'([A-Za-z0-9]{8,64})@/', $messageId, $m)) {
            $hash = $m[1];
        }

        $emailId = null;
        if (is_array($metadata) && isset($metadata[MessageAnnotator::META_EMAIL_ID]) && is_numeric($metadata[MessageAnnotator::META_EMAIL_ID]) && (int) $metadata[MessageAnnotator::META_EMAIL_ID] > 0) {
            $emailId = (int) $metadata[MessageAnnotator::META_EMAIL_ID];
        }

        $address = null !== $address && '' !== trim($address) ? trim($address) : null;

        return new self($hash, $emailId, $address);
    }
}
