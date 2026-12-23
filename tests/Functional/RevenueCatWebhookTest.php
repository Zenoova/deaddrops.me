<?php

namespace App\Tests\Functional;

use App\Billing\RevenueCat\RevenueCatClient;
use App\Billing\RevenueCat\RevenueCatConsumer;
use App\Entity\User;
use App\Repository\SubscriptionRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventMessage;
use Symfony\Component\RemoteEvent\RemoteEvent;

final class RevenueCatWebhookTest extends WebTestCase
{
    use FixturesTrait;

    private KernelBrowser $client;

    /** What the REST API of RevenueCat answers about the subscriptions of the customer. */
    private array $subscriptions = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        static::getContainer()->set(RevenueCatClient::class, new RevenueCatClient(
            new MockHttpClient(fn (): MockResponse => new MockResponse(json_encode(['subscriber' => ['subscriptions' => $this->subscriptions]]))),
            'sk_test',
        ));
        $this->createUser();
    }

    public function testTheWebhookNeedsTheSecretAndIsAppliedByTheWorker(): void
    {
        $body = json_encode(['api_version' => '1.0', 'event' => ['id' => 'evt-1', 'type' => 'TEST', 'app_user_id' => 'x']]);

        $this->client->request('POST', '/webhook/revenuecat', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer wrong'], content: $body);
        self::assertResponseStatusCodeSame(401);

        $this->client->request('POST', '/webhook/revenuecat', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer test-revenuecat-secret'], content: $body);
        self::assertResponseStatusCodeSame(202);

        $transport = static::getContainer()->get('messenger.transport.async');
        \assert($transport instanceof InMemoryTransport);
        $messages = array_map(static fn ($envelope): object => $envelope->getMessage(), $transport->getSent());
        self::assertCount(1, array_filter($messages, static fn (object $message): bool => $message instanceof ConsumeRemoteEventMessage));
    }

    public function testAPackGivesItsTokensOnceAndARefundTakesThemBack(): void
    {
        $purchase = ['type' => 'NON_RENEWING_PURCHASE', 'product_id' => 'tokens_500', 'transaction_id' => 'T1', 'store' => 'APP_STORE'];

        $this->consume('evt-1', $purchase);
        $this->consume('evt-1-again', $purchase);
        self::assertSame(500, $this->alice()->getTokenBalance());

        $this->consume('evt-2', ['type' => 'CANCELLATION', 'cancel_reason' => 'CUSTOMER_SUPPORT'] + $purchase);
        self::assertSame(0, $this->alice()->getTokenBalance());
    }

    public function testASubscriptionFollowsRevenueCatAndGivesMonthlyTokens(): void
    {
        $subscription = ['product_id' => 'premium_monthly', 'store' => 'PLAY_STORE'];
        $this->subscriptions = ['premium_monthly' => ['store' => 'play_store', 'expires_date' => (new \DateTimeImmutable('+1 month'))->format(\DATE_ATOM), 'unsubscribe_detected_at' => null, 'billing_issues_detected_at' => null, 'refunded_at' => null]];

        $this->consume('evt-1', ['type' => 'INITIAL_PURCHASE', 'transaction_id' => 'GPA.1'] + $subscription);
        $active = $this->subscriptionRepository()->findActiveFor($this->alice());
        self::assertNotNull($active);
        self::assertSame('google', $active->getProvider()->value);
        self::assertTrue($active->isAutoRenew());
        self::assertSame(100, $this->alice()->getTokenBalance());

        $this->consume('evt-2', ['type' => 'RENEWAL', 'transaction_id' => 'GPA.1..0'] + $subscription);
        $this->consume('evt-2-again', ['type' => 'RENEWAL', 'transaction_id' => 'GPA.1..0'] + $subscription);
        self::assertSame(200, $this->alice()->getTokenBalance());

        // Cancelled: still active until the end of the period, but does not renew
        $this->subscriptions['premium_monthly']['unsubscribe_detected_at'] = (new \DateTimeImmutable())->format(\DATE_ATOM);
        $this->consume('evt-3', ['type' => 'CANCELLATION', 'cancel_reason' => 'UNSUBSCRIBE', 'transaction_id' => 'GPA.1..0'] + $subscription);
        self::assertFalse($this->subscriptionRepository()->findActiveFor($this->alice())?->isAutoRenew());

        $this->subscriptions['premium_monthly']['expires_date'] = (new \DateTimeImmutable('-1 minute'))->format(\DATE_ATOM);
        $this->consume('evt-4', ['type' => 'EXPIRATION', 'transaction_id' => 'GPA.1..0'] + $subscription);
        self::assertNull($this->subscriptionRepository()->findActiveFor($this->alice()));
        // No tokens without a paid period
        self::assertSame(200, $this->alice()->getTokenBalance());
    }

    public function testTheFastRenewalsOfTheSandboxGiveTheTokensOnceAMonth(): void
    {
        $this->subscriptions = ['premium_monthly' => ['store' => 'app_store', 'expires_date' => (new \DateTimeImmutable('+1 day'))->format(\DATE_ATOM)]];
        $event = ['product_id' => 'premium_monthly', 'store' => 'APP_STORE', 'environment' => 'SANDBOX'];
        $day = static fn (string $date): int => (new \DateTimeImmutable($date.' UTC'))->getTimestamp() * 1000;

        $this->consume('evt-1', ['type' => 'INITIAL_PURCHASE', 'transaction_id' => 'S1', 'purchased_at_ms' => $day('2026-12-17')] + $event);
        $this->consume('evt-2', ['type' => 'RENEWAL', 'transaction_id' => 'S2', 'purchased_at_ms' => $day('2026-12-18')] + $event);
        self::assertSame(100, $this->alice()->getTokenBalance());

        $this->consume('evt-3', ['type' => 'RENEWAL', 'transaction_id' => 'S3', 'purchased_at_ms' => $day('2027-01-17')] + $event);
        self::assertSame(200, $this->alice()->getTokenBalance());
    }

    public function testEventsOfUnknownCustomersAreIgnored(): void
    {
        $this->consume('evt-1', ['type' => 'NON_RENEWING_PURCHASE', 'product_id' => 'tokens_100', 'transaction_id' => 'T9', 'app_user_id' => '$RCAnonymousID:abc']);

        self::assertSame(0, $this->alice()->getTokenBalance());
    }

    private function consume(string $id, array $event): void
    {
        $event += ['id' => $id, 'app_user_id' => $this->alice()->getBillingId()];
        static::getContainer()->get(RevenueCatConsumer::class)->consume(new RemoteEvent($event['type'], $id, $event));
    }

    private function alice(): User
    {
        $user = $this->em()->getRepository(User::class)->findOneBy(['username' => 'alice']);
        \assert($user instanceof User);
        $this->em()->refresh($user);

        return $user;
    }

    private function subscriptionRepository(): SubscriptionRepository
    {
        return static::getContainer()->get(SubscriptionRepository::class);
    }
}
