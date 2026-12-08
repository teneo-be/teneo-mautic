<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Webhook;

/**
 * Teneo event type to what Mautic should do.
 *
 *   message.bounced, bounce.suppress true   hard bounce: Do Not Contact, reason "bounced"
 *   message.bounced, bounce.suppress false  soft bounce: counted on the e-mail stat, no Do Not Contact
 *   message.expired                         soft bounce (Teneo gave up after the retry period; the address may still be fine)
 *   message.complained                      Do Not Contact, reason "unsubscribed" (Mautic's convention for a spam complaint)
 *   everything else                         nothing (delivered, opened and clicked are tracked by Mautic itself;
 *                                           dropped is the customer's own Flow Protector rule; webhook.test is a test)
 */
final class EventMapper
{
    public const HARD_BOUNCE = 'hard_bounce';
    public const SOFT_BOUNCE = 'soft_bounce';
    public const COMPLAINT   = 'complaint';

    /**
     * @return self::HARD_BOUNCE|self::SOFT_BOUNCE|self::COMPLAINT|null
     */
    public static function actionFor(TeneoEvent $event): ?string
    {
        return match ($event->type) {
            'message.bounced'    => true === $event->suppress ? self::HARD_BOUNCE : self::SOFT_BOUNCE,
            'message.expired'    => self::SOFT_BOUNCE,
            'message.complained' => self::COMPLAINT,
            default              => null,
        };
    }

    /** A short, single-line reason for the Mautic Do Not Contact record and the stat. */
    public static function reasonFor(TeneoEvent $event): string
    {
        $parts = ['Teneo '.str_replace('message.', '', $event->type)];
        if (null !== $event->category && '' !== $event->category) {
            $parts[] = '('.self::clean($event->category, 40).')';
        }
        if (null !== $event->feedbackType && '' !== $event->feedbackType) {
            $parts[] = '('.self::clean($event->feedbackType, 40).')';
        }
        if (null !== $event->smtpResponse && '' !== $event->smtpResponse) {
            $parts[] = ': '.self::clean($event->smtpResponse, 200);
        }

        return str_replace(' :', ':', implode(' ', $parts));
    }

    private static function clean(string $text, int $max): string
    {
        // Mautic strips <...> from a Do Not Contact comment, so keep the address but drop the brackets
        $text = trim((string) preg_replace('/\s+/', ' ', str_replace(['<', '>'], '', $text)));

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1).'…' : $text;
    }
}
