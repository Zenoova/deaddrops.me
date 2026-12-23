<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Deaddrop\DeaddropManager;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * @implements ProcessorInterface<mixed, null>
 */
final readonly class DeleteReportProcessor implements ProcessorInterface
{
    public function __construct(
        private OwnReport $ownReport,
        private DeaddropManager $manager,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        try {
            $this->manager->deleteEntry($this->ownReport->get($uriVariables));
        } catch (\DomainException $e) {
            throw new UnprocessableEntityHttpException($e->getMessage(), $e);
        }

        return null;
    }
}
