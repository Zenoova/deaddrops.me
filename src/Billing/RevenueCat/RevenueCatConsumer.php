<?php

namespace App\Billing\RevenueCat;

use App\Billing\BillingProvider;
use App\Billing\Catalog;
use App\Billing\SubscriptionManager;
use App\Billing\TokenTransactionType;
use App\Billing\TokenWallet;
use App\Entity\User;
use App\Repository\SubscriptionRepository;
use App\Repository\TokenTransactionRepository;
use App\Repository\UserRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\RemoteEvent\Attribute\AsRemoteEventConsumer;
use Symfony\Component\RemoteEvent\Consumer\ConsumerInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * Applies the events of RevenueCat: tokens for the packs bought, the subscriptions and their monthly tokens.
 * Events can come twice or out of order: every credit has a reference, and subscriptions are read back in full.
 *
 * @see https://www.revenuecat.com/docs/integrations/webhooks/event-types-and-fields
 */
#[AsRemoteEventConsumer('revenuecat')]
final readonly class RevenueCatConsumer implements ConsumerInterface
{
    public function __construct(
        private UserRepository $userRepository,
        private TokenWallet $wallet,
        private TokenTransactionRepository $transactionRepository,
        private SubscriptionSynchronizer $synchronizer,
        private SubscriptionManager $subscriptionManager,
        private SubscriptionRepository $subscriptionRepository,
        private Catalog $catalog,
        private LoggerInterface $logger,
    ) {
    }

    public function consume(RemoteEvent $event): void
    {
        $payload = $event->getPayload();
        $type = $event->getName();
        $productId = (string) ($payload['product_id'] ?? '');
        $transactionId = (string) ($payload['transaction_id'] ?? '');

        if ('TEST' === $type) {
            $this->logger->info('RevenueCat test event received.');

            return;
        }

        if ('TRANSFER' === $type) {
            foreach ([...($payload['transferred_from'] ?? []), ...($payload['transferred_to'] ?? [])] as $appUserId) {
                $user = $this->user([$appUserId]);
                if (null !== $user) {
                    $this->synchronizer->sync($user);
                }
            }

            return;
        }

        $user = $this->user([$payload['app_user_id'] ?? null, $payload['original_app_user_id'] ?? null, ...($payload['aliases'] ?? [])]);
        if (null === $user) {
            $this->logger->warning('RevenueCat event {type} for an unknown customer.', ['type' => $type, 'app_user_id' => $payload['app_user_id'] ?? null]);

            return;
        }

        $tokens = $this->catalog->tokensInPack($productId);
        if (null !== $tokens) {
            $this->applyPack($type, $user, $tokens, $transactionId, (string) ($payload['cancel_reason'] ?? ''));

            return;
        }

        if ($this->catalog->isSubscription($productId)) {
            $this->synchronizer->sync($user);

            // A paid period: its monthly tokens
            if (\in_array($type, ['INITIAL_PURCHASE', 'RENEWAL'], true) && '' !== $transactionId) {
                $subscription = $this->subscriptionRepository->findOneByExternalId(
                    BillingProvider::fromRevenueCatStore((string) ($payload['store'] ?? '')),
                    $user->getBillingId().':'.$productId,
                );
                if (null !== $subscription) {
                    $this->subscriptionManager->grantAllowance($subscription, $this->periodReference($payload, $user, $transactionId));
                }
            }
        }
    }

    /**
     * The paid period an event is about. The sandbox of the stores renews a monthly subscription far more often
     * (every day with TestFlight, every few minutes elsewhere): testers get the tokens once a calendar month.
     *
     * @param array<string, mixed> $payload
     */
    private function periodReference(array $payload, User $user, string $transactionId): string
    {
        if ('SANDBOX' !== ($payload['environment'] ?? null)) {
            return $transactionId;
        }

        $purchasedAt = isset($payload['purchased_at_ms']) ? intdiv((int) $payload['purchased_at_ms'], 1000) : time();

        return \sprintf('sandbox:%s:%s', $user->getBillingId(), gmdate('Y-m', $purchasedAt));
    }

    private function applyPack(string $type, User $user, int $tokens, string $transactionId, string $cancelReason): void
    {
        if ('' === $transactionId) {
            return;
        }

        if ('NON_RENEWING_PURCHASE' === $type) {
            $this->wallet->credit($user, $tokens, TokenTransactionType::Purchase, 'revenuecat:'.$transactionId);
        } elseif ('CANCELLATION' === $type && 'CUSTOMER_SUPPORT' === $cancelReason) {
            // Refunded by the store: the tokens of the pack are taken back, even if it makes the balance negative
            $purchase = $this->transactionRepository->findOneByReference('revenuecat:'.$transactionId);
            if (null !== $purchase) {
                $this->wallet->credit($purchase->getUser(), -$purchase->getAmount(), TokenTransactionType::Refund, 'refund:revenuecat:'.$transactionId);
            }
        }
    }

    /**
     * @param list<mixed> $appUserIds
     */
    private function user(array $appUserIds): ?User
    {
        foreach ($appUserIds as $appUserId) {
            if (\is_string($appUserId) && '' !== $appUserId) {
                $user = $this->userRepository->findOneBy(['billingId' => $appUserId]);
                if (null !== $user) {
                    return $user;
                }
            }
        }

        return null;
    }
}
