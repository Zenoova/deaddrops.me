<?php

namespace App\State;

use App\Entity\DeaddropReport;
use App\Repository\DeaddropReportRepository;
use App\State\Profile\CurrentUser;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The logbook entry of the member who asks: the entries of others are not found.
 */
final readonly class OwnReport
{
    public function __construct(
        private DeaddropReportRepository $reportRepository,
        private CurrentUser $currentUser,
    ) {
    }

    /**
     * @param array<string, mixed> $uriVariables
     */
    public function get(array $uriVariables): DeaddropReport
    {
        $report = $this->reportRepository->find((int) ($uriVariables['id'] ?? 0));
        if (null === $report || $report->getAuthor()?->getId() !== $this->currentUser->get()->getId()) {
            throw new NotFoundHttpException('Logbook entry not found.');
        }

        return $report;
    }
}
