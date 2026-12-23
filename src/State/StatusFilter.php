<?php

namespace App\State;

use App\Enum\DeaddropStatus;
use App\Security\PremiumVoter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The "status" parameter of the map and of its list view: which drops to show. Choosing is a Premium feature.
 */
final readonly class StatusFilter
{
    public function __construct(
        private Security $security,
    ) {
    }

    /**
     * @return list<DeaddropStatus>|null the statuses to show, in the order of the enum, null for all of them
     *
     * @throws AccessDeniedHttpException
     */
    public function fromParameter(mixed $parameter): ?array
    {
        if (!\is_string($parameter) || '' === $parameter) {
            return null;
        }
        $wanted = explode(',', $parameter);
        $statuses = array_values(array_filter(DeaddropStatus::cases(), static fn (DeaddropStatus $status): bool => \in_array($status->value, $wanted, true)));
        // Every status is the same as no choice: free for everybody
        if (\count($statuses) === \count(DeaddropStatus::cases())) {
            return null;
        }
        if (!$this->security->isGranted(PremiumVoter::PREMIUM)) {
            throw new AccessDeniedHttpException('Choosing the drops shown on the map is a feature of deaddrops.me Premium.');
        }

        return $statuses;
    }
}
