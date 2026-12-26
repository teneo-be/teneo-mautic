<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Model;

use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Model\EmailStatModel;
use Mautic\EmailBundle\Model\TransportCallback;
use Mautic\EmailBundle\MonitoredEmail\Search\ContactFinder;
use Mautic\LeadBundle\Entity\DoNotContact;
use MauticPlugin\TeneoMailerBundle\Webhook\FailureRecorderInterface;
use MauticPlugin\TeneoMailerBundle\Webhook\LinkHint;

/**
 * Turns a Teneo event into Mautic Do Not Contact records and e-mail stat updates.
 *
 * The caller (WebhookHandler) has already checked that a bounce belongs to this Mautic's relay account.
 *
 * Contact lookup, in this order:
 *   1. the hashId from X-Metadata or the Message-ID: the e-mail stat gives the exact contact and e-mail. For a bounce
 *      the stat must belong to the address that bounced (a contact may have changed address since). The hashId is
 *      the id Mautic made for one of its own sends, so a hash Mautic does not know changes nothing.
 *   2. the recipient address (hard bounces only, account already verified): every contact with that address.
 *   A complaint is only ever linked through the hashId. It has no address, and an address is never used for it.
 *
 * Rules:
 *   hard bounce  Do Not Contact "bounced" on the e-mail's channel, stat marked failed.
 *   soft bounce  entry on the stat (and the retry count); after 5 the stat is marked failed, as Mautic's own bounce
 *                processing does. No Do Not Contact.
 *   complaint    Do Not Contact "unsubscribed" on the e-mail's channel.
 *
 * Events come at least once. Every event id that is applied through a stat is written on the stat's bounce entry
 * (open_details.bounces[].event); an id found there is not applied again, for all three kinds. The address path
 * (no stat) needs no marker: Mautic's Do Not Contact for the same reason is idempotent.
 */
final class MauticFailureRecorder implements FailureRecorderInterface
{
    /** Same limit as Mautic's mailbox Bounce processor. */
    public const SOFT_BOUNCE_LIMIT = 5;

    public function __construct(
        private readonly TransportCallback $transportCallback,
        private readonly ContactFinder $contactFinder,
        private readonly EmailStatModel $emailStatModel,
    ) {
    }

    public function hardBounce(LinkHint $hint, string $reason, string $eventId): bool
    {
        if (null !== $hint->hashId && null !== ($stat = $this->statFor($hint, true))) {
            return $this->applyByHash($stat, $hint->hashId, $reason, DoNotContact::BOUNCED, $eventId);
        }

        if (null !== $hint->address && [] !== $this->contactFinder->findByAddress($hint->address)->getContacts()) {
            $this->transportCallback->addFailureByAddress($hint->address, $reason, DoNotContact::BOUNCED, $hint->emailId);

            return true;
        }

        return false;
    }

    public function softBounce(LinkHint $hint, string $reason, string $eventId): bool
    {
        $stat = $this->statFor($hint, true);
        if (null === $stat) {
            return false;
        }

        $details = $stat->getOpenDetails();
        if (!is_array($details)) {
            $details = [];
        }
        $bounces = is_array($details['bounces'] ?? null) ? $details['bounces'] : [];

        if (self::hasEvent($stat, $eventId)) {
            return true; // this event was recorded before (Teneo sends at least once)
        }

        $bounces[]          = ['datetime' => (new DateTimeHelper())->toUtcString(), 'reason' => $reason, 'type' => 'soft', 'event' => $eventId];
        $details['bounces'] = $bounces;
        $stat->setOpenDetails($details);

        $retries = (int) $stat->getRetryCount() + 1;
        $stat->setRetryCount($retries);
        if ($retries >= self::SOFT_BOUNCE_LIMIT) {
            $stat->setIsFailed(true);
        }

        $this->emailStatModel->saveEntity($stat);

        return true;
    }

    public function complaint(LinkHint $hint, string $reason, string $eventId): bool
    {
        // A complaint carries no relay account, and Teneo sends it to every endpoint that asked for complaints. It is
        // applied only when its hash is one of this Mautic's own sends. Never by address.
        if (null !== $hint->hashId && null !== ($stat = $this->statFor($hint, false))) {
            return $this->applyByHash($stat, $hint->hashId, $reason, DoNotContact::UNSUBSCRIBED, $eventId);
        }

        return false;
    }

    private function applyByHash(Stat $stat, string $hashId, string $reason, int $dncReason, string $eventId): bool
    {
        if (self::hasEvent($stat, $eventId)) {
            return true;
        }

        $before = self::bounceCount($stat);
        $this->transportCallback->addFailureByHashId($hashId, $reason, $dncReason);

        // Mautic appended a bounce entry to this stat that has no event id. Write the id on it, so a retry stops above.
        $details = $stat->getOpenDetails();
        if (is_array($details) && is_array($details['bounces'] ?? null) && self::bounceCount($stat) > $before) {
            $last = array_key_last($details['bounces']);
            if (is_array($details['bounces'][$last])) {
                $details['bounces'][$last]['event'] = $eventId;
                $stat->setOpenDetails($details);
                $this->emailStatModel->saveEntity($stat);
            }
        }

        return true;
    }

    private static function bounceCount(Stat $stat): int
    {
        $details = $stat->getOpenDetails();

        return is_array($details) && is_array($details['bounces'] ?? null) ? count($details['bounces']) : 0;
    }

    private static function hasEvent(Stat $stat, string $eventId): bool
    {
        $details = $stat->getOpenDetails();
        foreach (is_array($details) && is_array($details['bounces'] ?? null) ? $details['bounces'] : [] as $bounce) {
            if (is_array($bounce) && ($bounce['event'] ?? null) === $eventId) {
                return true;
            }
        }

        return false;
    }

    private function statFor(LinkHint $hint, bool $mustMatchAddress): ?Stat
    {
        if (null === $hint->hashId) {
            return null;
        }

        $stat = $this->contactFinder->findByHash($hint->hashId)->getStat();
        if (null === $stat) {
            return null;
        }

        if ($mustMatchAddress && null !== $hint->address) {
            $sentTo = $stat->getEmailAddress();
            if (is_string($sentTo) && '' !== $sentTo && 0 !== strcasecmp(trim($sentTo), $hint->address)) {
                return null;
            }
        }

        return $stat;
    }
}
