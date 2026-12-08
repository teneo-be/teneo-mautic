<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Webhook;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The whole callback in one place, without Mautic classes: verify, parse, map, record, answer.
 *
 * Answers (what Teneo does with them: any 2xx is success; anything else is retried for 5 days):
 *   200  processed (also when nothing was to do, or an event could not be linked: a retry would not help)
 *   400  not a Teneo batch (retrying the same body will not help, but a signed request is rare to be wrong)
 *   401  signature missing, wrong or too old (a retry carries a new timestamp, so a clock problem heals itself)
 *   503  no webhook secret configured yet, or Mautic failed while saving (a retry is wanted)
 */
final class WebhookHandler
{
    public function __construct(
        private readonly FailureRecorderInterface $recorder,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @param string[]              $secrets the whsec_ secrets from the settings
     * @param array<string, string> $headers lower-case header name => first value
     */
    public function handle(string $rawBody, array $headers, array $secrets, int $now): HandlerResponse
    {
        $verdict = SignatureVerifier::verify(
            $rawBody,
            $headers['webhook-id'] ?? '',
            $headers['webhook-timestamp'] ?? '',
            $headers['webhook-signature'] ?? '',
            $secrets,
            $now,
        );

        if (SignatureVerifier::NO_SECRET === $verdict) {
            $this->logger->error('Teneo webhook received but no valid webhook secret is set in the Teneo plugin settings.');

            return self::error(503, 'No webhook secret configured.');
        }
        if (SignatureVerifier::OK !== $verdict) {
            $this->logger->warning('Teneo webhook refused: signature check says '.$verdict.'.');

            return self::error(401, 'Invalid signature.');
        }

        try {
            $events = EventParser::parse($rawBody);
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('Teneo webhook refused: '.$e->getMessage());

            return self::error(400, $e->getMessage());
        }

        $linked   = 0;
        $unlinked = 0;
        $ignored  = 0;
        $failed   = 0;

        foreach ($events as $event) {
            $action = EventMapper::actionFor($event);
            if (null === $action) {
                ++$ignored;
                continue;
            }
            $reason = EventMapper::reasonFor($event);

            try {
                $found = match ($action) {
                    EventMapper::HARD_BOUNCE => $this->recorder->hardBounce($event->hint, $reason, $event->id),
                    EventMapper::SOFT_BOUNCE => $this->recorder->softBounce($event->hint, $reason, $event->id),
                    EventMapper::COMPLAINT   => $this->recorder->complaint($event->hint, $reason, $event->id),
                };
            } catch (\Throwable $e) {
                ++$failed;
                $this->logger->error('Teneo webhook: could not record event '.$event->id.' ('.$event->type.'): '.$e->getMessage());
                continue;
            }

            if ($found) {
                ++$linked;
            } else {
                ++$unlinked;
                $this->logger->warning(sprintf(
                    'Teneo webhook: %s event %s could not be linked to a contact (hash %s, address %s). Nothing was changed.',
                    $event->type,
                    $event->id,
                    $event->hint->hashId ?? 'none',
                    null !== $event->hint->address ? 'present' : 'none',
                ));
            }
        }

        if ($failed > 0) {
            // Mautic could not save: ask Teneo to send the batch again. Recording is safe to repeat.
            return self::error(503, 'Could not record every event, please retry.');
        }

        return new HandlerResponse(200, json_encode(['ok' => true, 'events' => count($events), 'linked' => $linked, 'unlinked' => $unlinked, 'ignored' => $ignored], JSON_THROW_ON_ERROR));
    }

    private static function error(int $status, string $message): HandlerResponse
    {
        return new HandlerResponse($status, json_encode(['ok' => false, 'error' => $message], JSON_THROW_ON_ERROR));
    }
}
