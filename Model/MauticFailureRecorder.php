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
 * Contact lookup, in this order:
 *   1. the hashId from X-Metadata or the Message-ID: the e-mail stat gives the exact contact and e-mail. For a bounce
 *      the stat must belong to the address that bounced (a contact may have changed address since); a complaint
 *      carries no address, so the hashId alone decides.
 *   2. the recipient address (bounces only): every contact with that address.
 *
 * Rules:
 *   hard bounce  Do Not Contact "bounced" on the e-mail's channel, stat marked failed.
 *   soft bounce  entry on the stat (and the retry count); after 5 the stat is marked failed, as Mautic's own bounce
 *                processing does. No Do Not Contact.
 *   complaint    Do Not Contact "unsubscribed" on the e-mail's channel.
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
        if (null !== $hint->hashId && null !== $this->statFor($hint, true)) {
            $this->transportCallback->addFailureByHashId($hint->hashId, $reason, DoNotContact::BOUNCED);

            return true;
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

        foreach ($bounces as $bounce) {
            if (is_array($bounce) && ($bounce['event'] ?? null) === $eventId) {
                return true; // this event was recorded before (Teneo sends at least once)
            }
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
        if (null !== $hint->hashId && null !== $this->statFor($hint, false)) {
            $this->transportCallback->addFailureByHashId($hint->hashId, $reason, DoNotContact::UNSUBSCRIBED);

            return true;
        }

        // A complaint without a usable hash has no address either, so there is nothing to look up.
        if (null !== $hint->address && [] !== $this->contactFinder->findByAddress($hint->address)->getContacts()) {
            $this->transportCallback->addFailureByAddress($hint->address, $reason, DoNotContact::UNSUBSCRIBED, $hint->emailId);

            return true;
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
