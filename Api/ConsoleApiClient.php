<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Api;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The part of the Teneo console API (v4) that manages webhook endpoints. OPTIONAL: the plugin works without it, you
 * can paste the webhook secret from the Webhooks page of the console instead.
 *
 * Needs an API key with the "webhooks" permission (tk_live_...), sent as a Bearer token. The secret of a new endpoint
 * (whsec_...) is shown by Teneo once, in the answer to the create call.
 */
class ConsoleApiClient
{
    private HttpClientInterface $client;

    public function __construct(?HttpClientInterface $client = null)
    {
        $this->client = $client ?? HttpClient::create(['timeout' => 20]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listWebhooks(string $baseUrl, string $apiKey): array
    {
        $answer = $this->call('GET', $baseUrl, $apiKey, '/api/v4/webhooks');

        return is_array($answer['data'] ?? null) ? $answer['data'] : [];
    }

    /**
     * @param string[]      $events   for example message.bounced
     * @param string[]|null $accounts relay account names, null = all
     *
     * @return array<string, mixed> the endpoint, with "secret" (shown once)
     */
    public function createWebhook(string $baseUrl, string $apiKey, string $url, array $events, ?array $accounts, string $description, string $idempotencyKey): array
    {
        $body = ['url' => $url, 'events' => array_values($events), 'description' => $description];
        if (null !== $accounts) {
            $body['accounts'] = array_values($accounts);
        }

        return $this->call('POST', $baseUrl, $apiKey, '/api/v4/webhooks', $body, ['Idempotency-Key' => $idempotencyKey]);
    }

    /**
     * Changes the relay accounts of an endpoint. Only the accounts are sent, nothing else is touched.
     *
     * @param string[]|null $accounts relay account names, null = all
     *
     * @return array<string, mixed> the endpoint as it is now
     */
    public function updateAccounts(string $baseUrl, string $apiKey, string $id, ?array $accounts): array
    {
        return $this->call('PATCH', $baseUrl, $apiKey, '/api/v4/webhooks/'.rawurlencode($id), ['accounts' => null === $accounts ? null : array_values($accounts)]);
    }

    /**
     * @return array<string, mixed> the endpoint, with the new "secret"; the old one keeps signing next to it for 24 hours
     */
    public function replaceSecret(string $baseUrl, string $apiKey, string $id): array
    {
        return $this->call('POST', $baseUrl, $apiKey, '/api/v4/webhooks/'.rawurlencode($id).'/secret');
    }

    /**
     * @return array<string, mixed>
     */
    public function testWebhook(string $baseUrl, string $apiKey, string $id): array
    {
        return $this->call('POST', $baseUrl, $apiKey, '/api/v4/webhooks/'.rawurlencode($id).'/test');
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $extraHeaders
     *
     * @return array<string, mixed>
     */
    private function call(string $method, string $baseUrl, string $apiKey, string $path, ?array $body = null, array $extraHeaders = []): array
    {
        $loopback = 1 === preg_match('#^http://(127\.0\.0\.1|localhost|\[::1\])(:\d+)?(/|$)#i', $baseUrl);
        if (!str_starts_with($baseUrl, 'https://') && !$loopback) {
            throw new ConsoleApiException('The console address must start with https://. The API key is never sent over plain http (except to 127.0.0.1 for testing).');
        }

        $options = ['headers' => ['Authorization' => 'Bearer '.$apiKey, 'Accept' => 'application/json'] + $extraHeaders];
        if (null !== $body) {
            $options['json'] = $body;
        }

        try {
            $response = $this->client->request($method, rtrim($baseUrl, '/').$path, $options);
            $status   = $response->getStatusCode();
            $content  = $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            throw new ConsoleApiException('Could not reach the Teneo console: '.$e->getMessage(), 0, $e);
        }

        $decoded = '' === $content ? [] : json_decode($content, true);
        if ($status < 200 || $status >= 300) {
            $message = is_array($decoded) ? ($decoded['message'] ?? $decoded['error'] ?? null) : null;
            $message = is_array($message) ? json_encode($message) : $message;

            throw new ConsoleApiException(sprintf('The Teneo console answered HTTP %d%s.', $status, is_string($message) && '' !== $message ? ': '.mb_substr($message, 0, 300) : ''));
        }

        return is_array($decoded) ? $decoded : [];
    }
}
