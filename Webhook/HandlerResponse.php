<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Webhook;

final class HandlerResponse
{
    public function __construct(
        public readonly int $status,
        public readonly string $body,
    ) {
    }
}
