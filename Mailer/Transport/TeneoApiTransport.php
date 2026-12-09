<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Mailer\Transport;

use MauticPlugin\TeneoMailerBundle\Mailer\Message\MessageAnnotator;
use MauticPlugin\TeneoMailerBundle\Mailer\TeneoCredentials;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractHttpTransport;
use Symfony\Component\Mime\RawMessage;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Sends the complete, already built MIME message through the Teneo Submission API (POST /api/v1/send.json).
 *
 * Why the raw message and not the field form: Mautic builds the whole message (tracking, unsubscribe headers,
 * attachments, inline images) and the "mime" form keeps every header and part byte for byte, and the envelope
 * recipients decide who receives. Why the API and not SMTP by default: Mautic may send the same message again after a
 * failure; the idempotence_key (the Message-ID) makes that safe for 4 hours, and a refusal comes back with a reason.
 *
 * The API answers HTTP 200 with {"success":1|0,...} in every case, so success is read from the body.
 */
class TeneoApiTransport extends AbstractHttpTransport
{
    public const DEFAULT_HOST = 'tlsrelay.teneo.be';
    public const PATH         = '/api/v1/send.json';
    public const MAX_ATTEMPTS = 3;

    /** Results the relay says to retry with the same idempotence_key. */
    private const RETRYABLE_REASONS = ['aborted_after_throttled', 'internal_error', 'skipped_batch_internal_error', 'skipped_batch_timeout'];

    private string $relayHost = self::DEFAULT_HOST;
    private ?int $relayPort = null;
    private string $relayScheme = 'https';

    /** @var callable(int):void */
    private $sleeper;

    public function __construct(
        private readonly TeneoCredentials $credentials,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
        ?callable $sleeper = null,
    ) {
        parent::__construct($client, $dispatcher, $logger);
        // microseconds; a test passes a no-op
        $this->sleeper = $sleeper ?? static function (int $microseconds): void {
            usleep($microseconds);
        };
    }

    public function setHost(?string $host): static
    {
        $this->relayHost = (null === $host || '' === $host || 'default' === $host) ? self::DEFAULT_HOST : $host;

        return $this;
    }

    public function setScheme(string $scheme): static
    {
        $this->relayScheme = 'http' === $scheme ? 'http' : 'https';

        return $this;
    }

    public function setPort(?int $port): static
    {
        $this->relayPort = $port;

        return $this;
    }

    public function __toString(): string
    {
        return sprintf('teneo+api://%s', $this->relayHost.(null !== $this->relayPort ? ':'.$this->relayPort : ''));
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        return parent::send(MessageAnnotator::annotate($message), $envelope);
    }

    /**
     * The JSON body for one message. Public so the unit tests can read it.
     *
     * @return array<string, mixed>
     */
    public function buildPayload(SentMessage $sentMessage): array
    {
        $raw     = $sentMessage->toString();
        $message = [
            'mailclass'           => $this->credentials->mailClass,
            'mime'                => $raw,
            // mime mode refuses from_email; without return_path the mail leaves with Return-Path <>
            'return_path'         => $sentMessage->getEnvelope()->getSender()->getAddress(),
            'envelope_recipients' => array_values(array_map(
                static fn ($recipient): string => $recipient->getAddress(),
                $sentMessage->getEnvelope()->getRecipients()
            )),
        ];

        $messageId = self::messageIdOf($raw);
        if (null !== $messageId) {
            $message['idempotence_key'] = $messageId;
        }

        return [
            'username' => $this->credentials->login,
            'password' => $this->credentials->password,
            'message'  => $message,
        ];
    }

    /** The Message-ID (without angle brackets) from the header block of a raw message, or null. */
    public static function messageIdOf(string $raw): ?string
    {
        $end    = strpos($raw, "\r\n\r\n");
        $header = false === $end ? $raw : substr($raw, 0, $end);
        // unfold, then find the header
        $header = preg_replace("/\r\n[ \t]+/", ' ', $header) ?? $header;
        if (1 === preg_match('/^Message-ID:\s*<([^>\r\n]+)>/mi', $header, $m)) {
            return $m[1];
        }

        return null;
    }

    protected function doSendHttp(SentMessage $message): ResponseInterface
    {
        try {
            $body = json_encode($this->buildPayload($message), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new TransportException('The message cannot be sent to Teneo: it is not valid UTF-8 JSON ('.$e->getMessage().').', 0, $e);
        }

        $url       = sprintf('%s://%s%s%s', $this->relayScheme, $this->relayHost, null !== $this->relayPort ? ':'.$this->relayPort : '', self::PATH);
        $attempt   = 0;
        $lastError = null;

        while (true) {
            ++$attempt;
            $response = $this->client->request('POST', $url, [
                'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
                'body'    => $body,
            ]);

            try {
                $status  = $response->getStatusCode();
                $content = $response->getContent(false);
            } catch (TransportExceptionInterface $e) {
                $lastError = new HttpTransportException('Could not reach the Teneo relay.', $response, 0, $e);
                if ($attempt < self::MAX_ATTEMPTS) {
                    $this->pause($attempt);
                    continue;
                }
                throw $lastError;
            }

            if ($status >= 500) {
                $lastError = new HttpTransportException(sprintf('Teneo answered HTTP %d.', $status), $response);
                if ($attempt < self::MAX_ATTEMPTS) {
                    $this->pause($attempt);
                    continue;
                }
                throw $lastError;
            }

            $result = json_decode($content, true);
            if (!is_array($result) || !array_key_exists('success', $result)) {
                throw new HttpTransportException(sprintf('Teneo answered something that is not a send result (HTTP %d).', $status), $response);
            }

            $reason = is_string($result['result_reason'] ?? null) ? $result['result_reason'] : '';

            if (1 === (int) $result['success'] || 'duplicate' === $reason) {
                if (is_string($result['message_id'] ?? null) && '' !== $result['message_id']) {
                    $message->setMessageId($result['message_id']);
                }

                return $response;
            }

            $error = is_string($result['error'] ?? null) ? $result['error'] : 'no reason given';

            if (in_array($reason, self::RETRYABLE_REASONS, true) && $attempt < self::MAX_ATTEMPTS) {
                $this->pause($attempt);
                continue;
            }

            throw new HttpTransportException(sprintf('Teneo did not accept the message: %s (%s).', $error, '' !== $reason ? $reason : 'no reason code'), $response);
        }
    }

    private function pause(int $attempt): void
    {
        // 0.3 s, then 1.2 s: the relay asks for a retry with the same idempotence_key, not for a long wait
        ($this->sleeper)((int) (300000 * (4 ** ($attempt - 1))));
    }
}
