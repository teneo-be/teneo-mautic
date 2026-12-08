<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Mailer\Message;

use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * Puts Mautic's own identifiers on a message so Teneo hands them back in every webhook event.
 *
 * Teneo returns exactly two headers in every event, complaints included: X-Tag and X-Metadata (JSON, at most 1000 bytes).
 * The hashId of Mautic (email_stats.tracking_hash, one per contact per send) is what Mautic needs to find the contact
 * and the e-mail, so it goes into X-Metadata. It also goes into the Message-ID (mtc-<hashId>@<from domain>), which
 * Teneo returns as data.message.message_id: a second way back if a provider's feedback report drops X- headers.
 *
 * Nothing here depends on Mautic classes: the Mautic message is read through method_exists() so the class can be
 * unit tested without Mautic. Headers the sender already set are never overwritten.
 */
final class MessageAnnotator
{
    public const TAG                = 'mautic';
    public const META_HASH          = 'mh';
    public const META_EMAIL_ID      = 'me';
    public const MESSAGE_ID_PREFIX  = 'mtc-';
    public const HASH_PATTERN       = '/^[A-Za-z0-9]{8,64}$/';
    private const MAX_METADATA_BYTES = 900;

    public static function annotate(RawMessage $message): RawMessage
    {
        if (!$message instanceof Email) {
            return $message;
        }

        $annotated = clone $message;
        $headers   = $annotated->getHeaders();

        [$hash, $emailId] = self::identifiers($annotated);

        if (!$headers->has('X-Tag')) {
            $tags = [self::TAG];
            if (null !== $emailId) {
                $tags[] = self::TAG.'-email-'.$emailId;
            }
            $headers->addTextHeader('X-Tag', implode(',', $tags));
        }

        if (null !== $hash) {
            if (!$headers->has('X-Metadata')) {
                $metadata = [self::META_HASH => $hash];
                if (null !== $emailId) {
                    $metadata[self::META_EMAIL_ID] = $emailId;
                }
                $json = json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if (false !== $json && strlen($json) <= self::MAX_METADATA_BYTES) {
                    $headers->addTextHeader('X-Metadata', $json);
                }
            }

            if (!$headers->has('Message-ID') && null !== ($domain = self::fromDomain($annotated))) {
                $headers->addIdHeader('Message-ID', self::MESSAGE_ID_PREFIX.$hash.'@'.$domain);
            }
        }

        return $annotated;
    }

    /**
     * @return array{0: ?string, 1: ?int} hashId and e-mail id, null when Mautic did not give one
     */
    private static function identifiers(Email $message): array
    {
        $hash    = null;
        $emailId = null;

        if (method_exists($message, 'getLeadIdHash')) {
            $candidate = $message->getLeadIdHash();
            if (is_string($candidate) && 1 === preg_match(self::HASH_PATTERN, $candidate)) {
                $hash = $candidate;
            }
        }

        if (method_exists($message, 'getMetadata')) {
            $all = $message->getMetadata();
            if (is_array($all)) {
                $meta = null;
                foreach ($message->getTo() as $address) {
                    if (isset($all[$address->getAddress()]) && is_array($all[$address->getAddress()])) {
                        $meta = $all[$address->getAddress()];
                        break;
                    }
                }
                if (null === $meta && 1 === count($all) && is_array(reset($all))) {
                    $meta = reset($all);
                }
                if (is_array($meta)) {
                    if (null === $hash && is_string($meta['hashId'] ?? null) && 1 === preg_match(self::HASH_PATTERN, $meta['hashId'])) {
                        $hash = $meta['hashId'];
                    }
                    if (isset($meta['emailId']) && is_numeric($meta['emailId']) && (int) $meta['emailId'] > 0) {
                        $emailId = (int) $meta['emailId'];
                    }
                }
            }
        }

        if (null === $emailId && $message->getHeaders()->has('X-EMAIL-ID')) {
            $value = trim($message->getHeaders()->get('X-EMAIL-ID')->getBodyAsString());
            if (ctype_digit($value) && (int) $value > 0) {
                $emailId = (int) $value;
            }
        }

        return [$hash, $emailId];
    }

    private static function fromDomain(Email $message): ?string
    {
        $from = $message->getFrom();
        if ([] === $from) {
            return null;
        }
        $address = $from[0]->getAddress();
        $domain  = substr((string) strrchr($address, '@'), 1);

        return 1 === preg_match('/^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$/', $domain) ? $domain : null;
    }
}
