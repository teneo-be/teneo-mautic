<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Webhook;

/**
 * One event of a Teneo webhook batch, reduced to what the Mautic side needs.
 */
final class TeneoEvent
{
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly LinkHint $hint,
        public readonly ?bool $suppress,
        public readonly ?string $category,
        public readonly ?string $smtpResponse,
        public readonly ?string $feedbackType,
    ) {
    }
}
