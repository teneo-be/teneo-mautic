<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Webhook;

/**
 * What the webhook handler asks Mautic to do. The Mautic implementation is Model\MauticFailureRecorder; tests use a fake.
 * Every method returns true when a Mautic contact was found and updated, false when the event could not be linked.
 * Events come at least once: every method must be safe to call twice with the same event.
 */
interface FailureRecorderInterface
{
    public function hardBounce(LinkHint $hint, string $reason, string $eventId): bool;

    public function softBounce(LinkHint $hint, string $reason, string $eventId): bool;

    public function complaint(LinkHint $hint, string $reason, string $eventId): bool;
}
