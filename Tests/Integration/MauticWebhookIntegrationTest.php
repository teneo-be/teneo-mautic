<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Tests\Integration;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\TeneoMailerBundle\Api\ConsoleApiClient;
use MauticPlugin\TeneoMailerBundle\Command\WebhookSetupCommand;
use MauticPlugin\TeneoMailerBundle\Form\Type\ConfigAuthType;
use MauticPlugin\TeneoMailerBundle\Integration\RelayAccountResolver;
use MauticPlugin\TeneoMailerBundle\Integration\TeneoIntegration;
use MauticPlugin\TeneoMailerBundle\Integration\TeneoSettings;
use MauticPlugin\TeneoMailerBundle\Model\MauticFailureRecorder;
use MauticPlugin\TeneoMailerBundle\Webhook\LinkHint;
use MauticPlugin\TeneoMailerBundle\Webhook\SignatureVerifier;
use MauticPlugin\TeneoMailerBundle\Webhook\WebhookHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The real WebhookHandler, MauticFailureRecorder, Mautic's TransportCallback, the database and the settings of a
 * running Mautic. Only the Teneo console API is a mock, and the batches are signed in the test.
 */
final class MauticWebhookIntegrationTest extends TestCase
{
    private const SECRET  = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw9XUb7x1c5mU=';
    private const ACCOUNT = 'orders';

    private static ContainerInterface $c;
    private EntityManagerInterface $em;

    /** @var int[] */
    private array $leadIds = [];
    /** @var array<string, mixed> */
    private array $savedKeys = [];
    private int $counter     = 0;

    public static function setUpBeforeClass(): void
    {
        $kernel = new \AppKernel('prod', false);
        $kernel->boot();
        self::$c = $kernel->getContainer();
    }

    protected function setUp(): void
    {
        $this->em        = self::$c->get('doctrine')->getManager();
        $this->savedKeys = $this->integrationKeys();
    }

    protected function tearDown(): void
    {
        $db = $this->em->getConnection();
        foreach ($this->leadIds as $id) {
            $db->executeStatement('DELETE FROM lead_donotcontact WHERE lead_id = ?', [$id]);
            $db->executeStatement('DELETE FROM email_stats WHERE lead_id = ?', [$id]);
            $db->executeStatement('DELETE FROM lead_event_log WHERE lead_id = ?', [$id]);
            $db->executeStatement('DELETE FROM leads WHERE id = ?', [$id]);
        }
        $this->setIntegrationKeys($this->savedKeys);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /** @return array{0: Lead, 1: Stat, 2: string, 3: string} lead, stat, hash, address */
    private function contactWithSend(): array
    {
        $this->counter++;
        $n       = $this->counter.substr(uniqid("", true), -8);
        $address = 'teneo-it-'.$n.'@example.net';
        $hash    = 'tit'.str_replace('.', '', uniqid('', true)).$this->counter;

        $lead = new Lead();
        $lead->setEmail($address);
        $this->em->persist($lead);
        $this->em->flush();
        $this->leadIds[] = (int) $lead->getId();

        $stat = new Stat();
        $stat->setLead($lead);
        $stat->setEmailAddress($address);
        $stat->setTrackingHash($hash);
        $stat->setDateSent(new \DateTime());
        $this->em->persist($stat);
        $this->em->flush();

        return [$lead, $stat, $hash, $address];
    }

    private function dnc(Lead $lead): array
    {
        return self::$c->get('doctrine')->getConnection()->fetchAllAssociative('SELECT reason, channel FROM lead_donotcontact WHERE lead_id = ?', [$lead->getId()]);
    }

    private function stat(Stat $stat): Stat
    {
        // read the row again from the database (the recorder may have changed it through another path)
        $this->em->refresh($stat);

        return $stat;
    }

    /** @param array<string, mixed> $data */
    private static function event(string $id, string $type, ?string $account, string $hash, ?string $to, array $data): array
    {
        $message = ['message_id' => '<mtc-'.$hash.'@example.com>', 'headers' => ['X-Tag' => 'mautic', 'X-Metadata' => json_encode(['mh' => $hash])]];
        if (null !== $account) {
            $message['relay_account'] = $account;
            $message['mail_class']    = $account;
        }
        if (null !== $to) {
            $message['to'] = $to;
        }

        return ['id' => $id, 'type' => $type, 'timestamp' => '2026-12-02T16:19:41Z', 'data' => ['message' => $message] + $data];
    }

    private static function hard(string $id, ?string $account, string $hash, ?string $to): array
    {
        return self::event($id, 'message.bounced', $account, $hash, $to, ['bounce' => ['category' => 'bad-mailbox', 'permanent' => true, 'suppress' => true], 'delivery' => ['smtp_response' => '550 5.1.1 User unknown']]);
    }

    private static function soft(string $id, ?string $account, string $hash, ?string $to): array
    {
        return self::event($id, 'message.bounced', $account, $hash, $to, ['bounce' => ['category' => 'mailbox-full', 'permanent' => true, 'suppress' => false], 'delivery' => ['smtp_response' => '552 mailbox full']]);
    }

    private static function complaint(string $id, string $hash): array
    {
        return self::event($id, 'message.complained', null, $hash, null, ['complaint' => ['feedback_type' => 'abuse']]);
    }

    /** Post a signed batch to the real handler, as Teneo would. Returns the decoded answer plus the status. */
    private function deliver(array $events, ?string $myAccount = self::ACCOUNT): array
    {
        $body = json_encode(['id' => 'bat_01TEST', 'version' => '2026-11-01', 'account' => 'ACME', 'sent_at' => gmdate('c'), 'events' => $events], JSON_UNESCAPED_SLASHES);
        $now  = time();
        $head = ['webhook-id' => 'bat_01TEST', 'webhook-timestamp' => (string) $now, 'webhook-signature' => SignatureVerifier::sign(self::SECRET, 'bat_01TEST', $now, $body)];

        $answer = self::$c->get(WebhookHandler::class)->handle($body, $head, [self::SECRET], $now, $myAccount);

        return ['status' => $answer->status] + (array) json_decode($answer->body, true);
    }

    /** @return array<string, mixed> */
    private function integrationKeys(): array
    {
        $keys = self::$c->get('mautic.integrations.helper')->getIntegration(TeneoIntegration::NAME)->getIntegrationConfiguration()->getApiKeys();

        return is_array($keys) ? $keys : [];
    }

    /** @param array<string, mixed> $keys */
    private function setIntegrationKeys(array $keys): void
    {
        $helper = self::$c->get('mautic.integrations.helper');
        $config = $helper->getIntegration(TeneoIntegration::NAME)->getIntegrationConfiguration();
        $config->setApiKeys($keys);
        $helper->saveIntegrationConfiguration($config);
    }

    // ---- 1. another relay account leaves contacts alone ----------------------------------------------------------

    public function testABounceOfAnotherRelayAccountLeavesTheContactAndTheStatUnchanged(): void
    {
        [$lead, $stat, $hash, $address] = $this->contactWithSend();

        $answer = $this->deliver([
            self::hard('evt_other_hard', 'other-app', $hash, $address),
            self::soft('evt_other_soft', 'other-app', $hash, $address),
            // same address, no hash: the address path must not be reachable from another account either
            self::hard('evt_other_addr', 'other-app', 'unknownhash0000000000', $address),
        ]);

        self::assertSame(200, $answer['status']);
        self::assertSame(3, $answer['other_account']);
        self::assertSame(0, $answer['linked']);
        self::assertSame([], $this->dnc($lead));
        $after = $this->stat($stat);
        self::assertFalse((bool) $after->getIsFailed());
        self::assertSame(0, (int) $after->getRetryCount());
        self::assertSame([], $after->getOpenDetails() ?: []);
    }

    public function testTheSameBounceOfOurOwnAccountIsApplied(): void
    {
        [$lead, $stat, $hash, $address] = $this->contactWithSend();

        $answer = $this->deliver([self::hard('evt_own_hard', 'ORDERS', $hash, $address)]);

        self::assertSame(1, $answer['linked']);
        self::assertSame([DoNotContact::BOUNCED], array_map(static fn ($r) => (int) $r['reason'], $this->dnc($lead)));
        self::assertTrue((bool) $this->stat($stat)->getIsFailed());
    }

    public function testAHardBounceOfOurAccountWithoutHashStillUsesTheAddress(): void
    {
        [$lead, , , $address] = $this->contactWithSend();

        $this->deliver([self::hard('evt_addr', self::ACCOUNT, 'unknownhash0000000001', $address)]);

        self::assertSame([DoNotContact::BOUNCED], array_map(static fn ($r) => (int) $r['reason'], $this->dnc($lead)));
    }

    // ---- 2. complaints: by hash only -----------------------------------------------------------------------------

    public function testAComplaintForAMessageThisMauticSentIsApplied(): void
    {
        [$lead, $stat, $hash] = $this->contactWithSend();

        $answer = $this->deliver([self::complaint('evt_c1', $hash)]);

        self::assertSame(1, $answer['linked']);
        self::assertSame([DoNotContact::UNSUBSCRIBED], array_map(static fn ($r) => (int) $r['reason'], $this->dnc($lead)));
        self::assertFalse((bool) $this->stat($stat)->getIsFailed(), 'a complaint does not mark the send as failed');
    }

    public function testAComplaintForAHashMauticDoesNotKnowChangesNothing(): void
    {
        [$lead, , , $address] = $this->contactWithSend();

        $answer = $this->deliver([self::complaint('evt_c2', 'someoneelseshash00000000')]);

        self::assertSame(200, $answer['status']);
        self::assertSame(1, $answer['unlinked']);
        self::assertSame([], $this->dnc($lead));

        // never through an address, even if one were present
        $recorder = self::$c->get(MauticFailureRecorder::class);
        self::assertFalse($recorder->complaint(new LinkHint(null, null, $address), 'Teneo complained', 'evt_c3'));
        self::assertFalse($recorder->complaint(new LinkHint('someoneelseshash00000000', null, $address), 'Teneo complained', 'evt_c4'));
        self::assertSame([], $this->dnc($lead));
    }

    // ---- 3. a retried batch is recorded once ---------------------------------------------------------------------

    public function testRetryingABatchRecordsEachEventOnce(): void
    {
        [$hardLead, $hardStat, $hardHash, $hardAddress] = $this->contactWithSend();
        [$softLead, $softStat, $softHash, $softAddress] = $this->contactWithSend();
        [$compLead, $compStat, $compHash]               = $this->contactWithSend();

        $events = [
            self::hard('evt_r_hard', self::ACCOUNT, $hardHash, $hardAddress),
            self::soft('evt_r_soft', self::ACCOUNT, $softHash, $softAddress),
            self::complaint('evt_r_comp', $compHash),
        ];

        foreach ([1, 2, 3] as $attempt) {
            $answer = $this->deliver($events);
            self::assertSame(200, $answer['status'], 'attempt '.$attempt);
            self::assertSame(3, $answer['linked'], 'attempt '.$attempt);
        }

        $hard = $this->stat($hardStat)->getOpenDetails();
        self::assertCount(1, $hard['bounces'], 'hard bounce recorded once');
        self::assertSame('evt_r_hard', $hard['bounces'][0]['event']);
        self::assertCount(1, $this->dnc($hardLead));

        $soft = $this->stat($softStat);
        self::assertCount(1, $soft->getOpenDetails()['bounces'], 'soft bounce recorded once');
        self::assertSame(1, (int) $soft->getRetryCount());

        $comp = $this->stat($compStat)->getOpenDetails();
        self::assertCount(1, $comp['bounces'], 'complaint recorded once');
        self::assertSame('evt_r_comp', $comp['bounces'][0]['event']);
        self::assertCount(1, $this->dnc($compLead));
    }

    public function testTwoDifferentEventsOnTheSameSendAreBothRecorded(): void
    {
        [, $stat, $hash, $address] = $this->contactWithSend();

        $this->deliver([self::soft('evt_d1', self::ACCOUNT, $hash, $address)]);
        $this->deliver([self::soft('evt_d2', self::ACCOUNT, $hash, $address)]);
        $this->deliver([self::soft('evt_d1', self::ACCOUNT, $hash, $address)]);

        $after = $this->stat($stat);
        self::assertSame(2, (int) $after->getRetryCount());
        self::assertSame(['evt_d1', 'evt_d2'], array_column($after->getOpenDetails()['bounces'], 'event'));
    }

    // ---- 4. secrets ---------------------------------------------------------------------------------------------

    public function testAddingASecretKeepsTheOthers(): void
    {
        $settings = self::$c->get(TeneoSettings::class);
        $this->setIntegrationKeys([ConfigAuthType::FIELD_WEBHOOK_SECRET => 'whsec_AAA whsec_BBB'] + $this->savedKeys);

        $settings->addWebhookSecret('whsec_CCC');
        $settings->addWebhookSecret('whsec_BBB'); // already there, not added twice

        self::assertSame(['whsec_AAA', 'whsec_BBB', 'whsec_CCC'], $settings->webhookSecrets());
    }

    // ---- 5. relay account and the setup command -------------------------------------------------------------------

    public function testTheRelayAccountComesFromTheDsnOrTheSetting(): void
    {
        $resolver = self::$c->get(RelayAccountResolver::class);
        $this->setIntegrationKeys([ConfigAuthType::FIELD_RELAY_ACCOUNT => ''] + $this->savedKeys);
        // the test Mautic has mailer_dsn teneo+api://orders:...
        self::assertSame('orders', $resolver->resolve());

        $this->setIntegrationKeys([ConfigAuthType::FIELD_RELAY_ACCOUNT => 'billing'] + $this->savedKeys);
        self::assertSame('billing', $resolver->resolve());
    }

    /**
     * @param MockResponse[] $responses
     *
     * @return array{0: CommandTester, 1: array<int, array{method: string, url: string, body: mixed}>}
     */
    private function runSetup(array $responses, array $input = [], ?string $account = self::ACCOUNT): array
    {
        $requests = [];
        $client   = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses, &$requests): MockResponse {
            $requests[] = ['method' => $method, 'url' => $url, 'body' => isset($options['body']) ? json_decode($options['body'], true) : null];

            return array_shift($responses) ?? throw new \LogicException('unexpected request '.$method.' '.$url);
        });

        $settings = self::$c->get(TeneoSettings::class);
        $resolver = new class($settings, self::$c->get('mautic.helper.core_parameters'), $account) extends RelayAccountResolver {
            public function __construct(TeneoSettings $s, $p, private readonly ?string $fixed)
            {
                parent::__construct($s, $p);
            }

            public function resolve(): ?string
            {
                return $this->fixed;
            }
        };

        $command = new WebhookSetupCommand($settings, new ConsoleApiClient($client), self::$c->get('mautic.helper.core_parameters'), $resolver);
        $tester  = new CommandTester($command);
        $tester->execute($input + ['--url' => 'https://m.example/mailer/callback']);

        return [$tester, &$requests];
    }

    private function withApiKey(string $secrets = ''): void
    {
        $this->setIntegrationKeys([ConfigAuthType::FIELD_API_KEY => 'tk_live_test', ConfigAuthType::FIELD_WEBHOOK_SECRET => $secrets] + $this->savedKeys);
    }

    private static function json(array $data, int $code = 200): MockResponse
    {
        return new MockResponse(json_encode($data), ['http_code' => $code]);
    }

    public function testSetupCreatesAnEndpointForTheOwnAccountAndKeepsOtherSecrets(): void
    {
        $this->withApiKey('whsec_OLD1 whsec_OLD2');

        [$tester, $requests] = $this->runSetup([self::json(['data' => []]), self::json(['id' => 'we_1', 'secret' => 'whsec_NEW'], 201)]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame('POST', $requests[1]['method']);
        self::assertSame(['orders'], $requests[1]['body']['accounts']);
        self::assertSame(['whsec_OLD1', 'whsec_OLD2', 'whsec_NEW'], self::$c->get(TeneoSettings::class)->webhookSecrets());
    }

    public function testSetupNarrowsAnAllAccountsEndpointFromAnEarlierVersion(): void
    {
        $this->withApiKey('whsec_KEEP');

        [$tester, $requests] = $this->runSetup([
            self::json(['data' => [['id' => 'we_9', 'url' => 'https://m.example/mailer/callback', 'state' => 'active', 'accounts' => null]]]),
            self::json(['id' => 'we_9', 'accounts' => ['orders']]),
        ]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertCount(2, $requests, 'no second endpoint is created');
        self::assertSame('PATCH', $requests[1]['method']);
        self::assertSame(['accounts' => ['orders']], $requests[1]['body']);
        self::assertSame(['whsec_KEEP'], self::$c->get(TeneoSettings::class)->webhookSecrets());
    }

    public function testSetupCorrectsAnEndpointLimitedToAnotherAccountAndLeavesACorrectOneAlone(): void
    {
        $this->withApiKey('whsec_KEEP');

        [$tester, $requests] = $this->runSetup([
            self::json(['data' => [['id' => 'we_1', 'url' => 'https://m.example/mailer/callback', 'accounts' => ['other-app']]]]),
            self::json(['id' => 'we_1', 'accounts' => ['orders']]),
        ]);
        self::assertSame(0, $tester->getStatusCode());
        self::assertSame('PATCH', $requests[1]['method']);

        [$tester, $requests] = $this->runSetup([
            self::json(['data' => [['id' => 'we_1', 'url' => 'https://m.example/mailer/callback', 'accounts' => ['ORDERS']]]]),
        ]);
        self::assertSame(0, $tester->getStatusCode());
        self::assertCount(1, $requests, 'a correctly scoped endpoint is not touched');
    }

    public function testSetupPrefersAnEndpointThatIsAlreadyScopedOverAnOpenOneAtTheSameAddress(): void
    {
        $this->withApiKey();

        [$tester, $requests] = $this->runSetup([
            self::json(['data' => [
                ['id' => 'we_open', 'url' => 'https://m.example/mailer/callback', 'accounts' => null],
                ['id' => 'we_scoped', 'url' => 'https://m.example/mailer/callback', 'accounts' => ['orders']],
            ]]),
        ]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertCount(1, $requests);
    }

    public function testRotatingASecretKeepsTheOtherSecrets(): void
    {
        $this->withApiKey('whsec_A whsec_B');

        [$tester] = $this->runSetup(
            [
                self::json(['data' => [['id' => 'we_1', 'url' => 'https://m.example/mailer/callback', 'accounts' => ['orders']]]]),
                self::json(['id' => 'we_1', 'secret' => 'whsec_ROTATED']),
            ],
            ['--replace-secret' => true],
        );

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(['whsec_A', 'whsec_B', 'whsec_ROTATED'], self::$c->get(TeneoSettings::class)->webhookSecrets());
    }

    public function testSetupRefusesWhenTheOwnAccountIsUnknownAndNeverFallsBackToAllAccounts(): void
    {
        $this->withApiKey();

        [$tester, $requests] = $this->runSetup([], [], null);

        self::assertSame(1, $tester->getStatusCode());
        self::assertSame([], $requests);
        self::assertStringContainsString('never created for all accounts', preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    public function testSetupRefusesAnAccountThatIsNotTheOwnOne(): void
    {
        $this->withApiKey();

        [$tester, $requests] = $this->runSetup([], ['--account' => ['other-app']]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertSame([], $requests);
    }
}
