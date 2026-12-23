<?php

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Post;
use App\Enum\DeaddropStatus;
use App\Enum\LogType;
use App\Security\DeaddropVoter;
use App\State\CreateReportProcessor;
use App\State\DeleteReportProcessor;
use App\State\ReportCollectionProvider;
use App\State\UpdateReportProcessor;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;

/**
 * An entry of the logbook of a drop: found it, couldn't find it, it's dead, or a note. Members only.
 */
#[ApiResource(
    shortName: 'Report',
    operations: [
        new GetCollection(
            uriTemplate: '/deaddrops/{deaddropId}/reports',
            uriVariables: ['deaddropId' => new Link(fromClass: DeaddropView::class)],
            requirements: ['deaddropId' => '\d+'],
            paginationEnabled: false,
            security: 'is_granted("'.DeaddropVoter::VIEW_DETAILS.'")',
            securityMessage: 'You must be logged in to read the logbook.',
            provider: ReportCollectionProvider::class,
        ),
        new Post(
            uriTemplate: '/deaddrops/{deaddropId}/reports',
            uriVariables: ['deaddropId' => new Link(fromClass: DeaddropView::class)],
            requirements: ['deaddropId' => '\d+'],
            description: 'Signs the logbook. Send JSON, or multipart/form-data to add a "photo".',
            inputFormats: ['json' => ['application/json'], 'jsonld' => ['application/ld+json'], 'multipart' => ['multipart/form-data']],
            security: 'is_granted("'.DeaddropVoter::REPORT.'")',
            securityMessage: 'You must be logged in to write in the logbook.',
            input: ReportInput::class,
            read: false,
            processor: CreateReportProcessor::class,
        ),
        new Post(
            uriTemplate: '/reports/{id}',
            status: 200,
            requirements: ['id' => '\d+'],
            description: 'Changes your entry: send it whole, a missing comment is cleared. The picture stays, unless a new "photo" or "removePhoto" is sent.',
            inputFormats: ['json' => ['application/json'], 'jsonld' => ['application/ld+json'], 'multipart' => ['multipart/form-data']],
            security: 'is_granted("ROLE_USER")',
            input: ReportInput::class,
            read: false,
            processor: UpdateReportProcessor::class,
        ),
        new Delete(
            uriTemplate: '/reports/{id}',
            requirements: ['id' => '\d+'],
            description: 'Removes your entry and its picture.',
            security: 'is_granted("ROLE_USER")',
            read: false,
            processor: DeleteReportProcessor::class,
        ),
    ],
)]
final readonly class ReportView
{
    public function __construct(
        #[ApiProperty(identifier: true)]
        public int $id,
        public LogType $type,
        #[ApiProperty(description: 'The status this entry gave to the drop, null for a note.')]
        public ?DeaddropStatus $status,
        public ?string $comment,
        public ?string $author,
        #[ApiProperty(description: 'The day of the visit.')]
        #[Context([DateTimeNormalizer::FORMAT_KEY => 'Y-m-d'])]
        public \DateTimeImmutable $visitedOn,
        #[ApiProperty(description: 'Picture taken during the visit.')]
        public ?string $photo,
        public \DateTimeImmutable $createdAt,
    ) {
    }
}
