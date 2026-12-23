<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\ReportInput;
use App\ApiResource\ReportView;
use App\Deaddrop\DeaddropManager;
use App\Storage\InvalidImageException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * @implements ProcessorInterface<ReportInput, ReportView>
 */
final readonly class UpdateReportProcessor implements ProcessorInterface
{
    public function __construct(
        private OwnReport $ownReport,
        private DeaddropManager $manager,
        private ReportViewFactory $viewFactory,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ReportView
    {
        $report = $this->ownReport->get($uriVariables);
        \assert(null !== $data->type);

        try {
            $this->manager->editEntry(
                $report,
                $data->type,
                $data->comment,
                $data->visitedOn,
                null === $data->photo ? null : (string) file_get_contents($data->photo->getPathname()),
                null !== $data->removePhoto,
            );
        } catch (InvalidImageException|\DomainException $e) {
            throw new UnprocessableEntityHttpException($e->getMessage(), $e);
        }

        return $this->viewFactory->create($report);
    }
}
