<?php

namespace App\State\Deaddrop;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\DeaddropSummary;
use App\Deaddrop\DeaddropSummaries;
use App\Entity\Deaddrop;
use App\Entity\User;
use App\Enum\DeaddropState;
use App\Enum\DeaddropStatus;
use App\Geo\BoundingBox;
use App\Repository\DeaddropListRepository;
use App\Repository\DeaddropReportRepository;
use App\Repository\DeaddropRepository;
use App\Security\PremiumVoter;
use App\State\StatusFilter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @implements ProviderInterface<DeaddropSummary>
 */
final readonly class DeaddropSummaryProvider implements ProviderInterface
{
    private const int IN_VIEW_LIMIT = 200;

    public function __construct(
        private DeaddropRepository $deaddropRepository,
        private DeaddropReportRepository $reportRepository,
        private DeaddropListRepository $listRepository,
        private DeaddropSummaries $summaries,
        private StatusFilter $statusFilter,
        private Security $security,
    ) {
    }

    /**
     * @return list<DeaddropSummary>
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $parameters = $operation->getParameters();
        $user = $this->security->getUser();
        $user = $user instanceof User ? $user : null;

        // Sorting is a Premium feature: checked before any work.
        $sort = $parameters?->get('sort')?->getValue();
        $sort = \is_string($sort) && '' !== $sort ? $sort : null;
        if (null !== $sort && !$this->security->isGranted(PremiumVoter::PREMIUM)) {
            throw new AccessDeniedHttpException('Sorting is a feature of deaddrops.me Premium.');
        }
        $latitude = $parameters?->get('lat')?->getValue();
        $longitude = $parameters?->get('lng')?->getValue();
        [$latitude, $longitude] = is_numeric($latitude) && is_numeric($longitude) ? [(float) $latitude, (float) $longitude] : [null, null];

        if ('deaddrop_summary_logged' === $operation->getName()) {
            \assert(null !== $user);
            $summaries = [];
            foreach ($this->reportRepository->findLatestPerDeaddropBy($user) as $entry) {
                $summary = $this->summaries->create($entry->getDeaddrop(), true);
                $summary->lastLogType = $entry->getType();
                $summary->lastLogVisitedOn = $entry->getVisitedOn();
                $summaries[] = $summary;
            }

            return $this->summaries->finish($summaries, $sort, $latitude, $longitude);
        }

        $deaddrops = match ($operation->getName()) {
            'deaddrop_summary_in_view' => $this->inView((string) $parameters?->get('bbox')?->getValue(), $this->statusFilter->fromParameter($parameters?->get('status')?->getValue())),
            'deaddrop_summary_by_ids' => $this->deaddropRepository->findVisibleAmong(array_map(intval(...), explode(',', (string) $parameters?->get('ids')?->getValue())), $user),
            'deaddrop_summary_search' => $this->deaddropRepository->searchByName((string) $parameters?->get('q')?->getValue()),
            'deaddrop_summary_mine' => $this->deaddropRepository->findByAuthor($user ?? throw new \LogicException(), DeaddropState::from((string) $parameters?->get('state')?->getValue())),
            'deaddrop_summary_list' => $this->inList((int) ($uriVariables['id'] ?? 0), $user),
            default => throw new \LogicException('Unknown operation.'),
        };

        return $this->summaries->finish($this->summaries->createAll($deaddrops, $user), $sort, $latitude, $longitude);
    }

    /**
     * @param list<DeaddropStatus>|null $statuses
     *
     * @return list<Deaddrop>
     */
    private function inView(string $bbox, ?array $statuses): array
    {
        try {
            $box = BoundingBox::fromString($bbox);
        } catch (\InvalidArgumentException $e) {
            throw new BadRequestHttpException($e->getMessage(), $e);
        }

        $ids = array_map(static fn (array $row): int => $row['id'], $this->deaddropRepository->findMarkersInBounds($box, self::IN_VIEW_LIMIT, $statuses));

        return [] === $ids ? [] : $this->deaddropRepository->findBy(['id' => $ids], ['name' => 'ASC']);
    }

    /**
     * @return list<Deaddrop> the visible drops of a list of the user
     */
    private function inList(int $listId, ?User $user): array
    {
        $list = null !== $user ? $this->listRepository->findOneOwnedBy($listId, $user) : null;
        if (null === $list) {
            throw new NotFoundHttpException('List not found.');
        }

        // A drop unpublished since it was added stays in the list, but only its author sees it.
        return array_values(array_filter($this->listRepository->findDeaddrops($list), static fn (Deaddrop $deaddrop): bool => $deaddrop->isVisibleTo($user)));
    }
}
