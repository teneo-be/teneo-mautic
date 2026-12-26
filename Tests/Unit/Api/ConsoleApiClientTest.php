<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Tests\Unit\Api;

use MauticPlugin\TeneoMailerBundle\Api\ConsoleApiClient;
use MauticPlugin\TeneoMailerBundle\Api\ConsoleApiException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ConsoleApiClientTest extends TestCase
{
    /** @var array<int, array{method: string, url: string, options: array<string, mixed>}> */
    private array $requests = [];

    private function client(MockResponse ...$responses): ConsoleApiClient
    {
        return new ConsoleApiClient(new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($responses) ?? throw new \LogicException('extra request');
        }));
    }

    public function testCreateSendsBearerKeyBodyAndIdempotencyKey(): void
    {
        $c = $this->client(new MockResponse(json_encode(['id' => 'we_1', 'secret' => 'whsec_abc']), ['http_code' => 201]));
        $out = $c->createWebhook('https://console.teneo.be/', 'tk_live_x', 'https://m.example/mailer/callback', ['message.bounced'], ['orders'], 'Mautic', 'key-1');

        self::assertSame('whsec_abc', $out['secret']);
        $r = $this->requests[0];
        self::assertSame('POST', $r['method']);
        self::assertSame('https://console.teneo.be/api/v4/webhooks', $r['url']);
        $headers = implode("\n", $r['options']['headers']);
        self::assertStringContainsString('Authorization: Bearer tk_live_x', $headers);
        self::assertStringContainsString('Idempotency-Key: key-1', $headers);
        self::assertSame(['url' => 'https://m.example/mailer/callback', 'events' => ['message.bounced'], 'description' => 'Mautic', 'accounts' => ['orders']], json_decode($r['options']['body'], true));
    }

    public function testUpdateAccountsPatchesOnlyTheAccounts(): void
    {
        $c = $this->client(new MockResponse(json_encode(['id' => 'we_1', 'accounts' => ['orders']])));
        $out = $c->updateAccounts('https://console.teneo.be', 'k', 'we_1', ['orders']);

        self::assertSame(['orders'], $out['accounts']);
        $r = $this->requests[0];
        self::assertSame('PATCH', $r['method']);
        self::assertSame('https://console.teneo.be/api/v4/webhooks/we_1', $r['url']);
        self::assertSame(['accounts' => ['orders']], json_decode($r['options']['body'], true));
    }

    public function testAccountsAreLeftOutWhenNull(): void
    {
        $c = $this->client(new MockResponse('{"id":"we_1","secret":"whsec_abc"}', ['http_code' => 201]));
        $c->createWebhook('https://console.teneo.be', 'k', 'https://m.example/c', ['message.bounced'], null, 'd', 'k1');

        self::assertArrayNotHasKey('accounts', json_decode($this->requests[0]['options']['body'], true));
    }

    public function testListReadsTheDataArray(): void
    {
        $c = $this->client(new MockResponse(json_encode(['data' => [['id' => 'we_1', 'url' => 'https://a']]])));

        self::assertSame('we_1', $c->listWebhooks('https://console.teneo.be', 'k')[0]['id']);
    }

    public function testErrorsCarryTheStatusButNeverTheKey(): void
    {
        $c = $this->client(new MockResponse(json_encode(['message' => 'The credential does not have the webhooks scope.']), ['http_code' => 403]));

        try {
            $c->listWebhooks('https://console.teneo.be', 'tk_live_secretkey');
            self::fail('no exception');
        } catch (ConsoleApiException $e) {
            self::assertStringContainsString('403', $e->getMessage());
            self::assertStringContainsString('webhooks scope', $e->getMessage());
            self::assertStringNotContainsString('tk_live_secretkey', $e->getMessage());
        }
    }

    public function testNeverSendsTheKeyOverPlainHttp(): void
    {
        $c = $this->client();

        $this->expectException(ConsoleApiException::class);
        $c->listWebhooks('http://console.teneo.be', 'k');
    }

    public function testLoopbackMayUseHttpForTesting(): void
    {
        $c = $this->client(new MockResponse('{"data":[]}'));
        self::assertSame([], $c->listWebhooks('http://127.0.0.1:8090', 'k'));

        $this->expectException(ConsoleApiException::class);
        $this->client()->listWebhooks('http://127.0.0.1.evil.example', 'k');
    }

    public function testRotateAndTestUseTheEndpointId(): void
    {
        $c = $this->client(new MockResponse('{"secret":"whsec_new"}'), new MockResponse('{"ok":true,"message":"fine"}'));
        $c->replaceSecret('https://console.teneo.be', 'k', 'we_1');
        $c->testWebhook('https://console.teneo.be', 'k', 'we_1');

        self::assertSame('https://console.teneo.be/api/v4/webhooks/we_1/secret', $this->requests[0]['url']);
        self::assertSame('https://console.teneo.be/api/v4/webhooks/we_1/test', $this->requests[1]['url']);
    }
}
