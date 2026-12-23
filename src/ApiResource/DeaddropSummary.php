<?php

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use App\Deaddrop\DeaddropSort;
use App\Enum\DeaddropState;
use App\Enum\DeaddropStatus;
use App\Enum\DropType;
use App\Enum\LogType;
use App\State\Deaddrop\DeaddropSummaryProvider;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A drop in a list: the map's list view, search results, profiles.
 */
#[ApiResource(
    shortName: 'DeaddropSummary',
    operations: [
        new GetCollection(
            uriTemplate: '/deaddrops/in-view',
            name: 'deaddrop_summary_in_view',
            description: 'Published drops inside a bounding box, for the list view of the map. At most 200.',
            paginationEnabled: false,
            provider: DeaddropSummaryProvider::class,
            parameters: [
                'bbox' => new QueryParameter(
                    schema: ['type' => 'string', 'example' => '2.25,48.81,2.42,48.90'],
                    description: 'Bounding box as "west,south,east,north" in degrees.',
                    required: true,
                    constraints: [new Assert\NotBlank(), new Assert\Regex(pattern: '/^-?\d+(\.\d+)?(,-?\d+(\.\d+)?){3}$/', message: 'Expected "west,south,east,north".')],
                ),
                'status' => new QueryParameter(
                    schema: ['type' => 'string', 'example' => 'working,unconfirmed'],
                    description: 'Premium. Only the drops with these statuses, as for /markers.',
                    constraints: [new Assert\Regex(pattern: '/^(working|unconfirmed|dead)(,(working|unconfirmed|dead))*$/', message: 'Expected statuses among working, unconfirmed and dead, separated by commas.')],
                ),
                'sort' => new QueryParameter(
                    schema: ['type' => 'string', 'enum' => DeaddropSort::VALUES],
                    description: 'Premium. "name", "distance" (with lat and lng), "found" (most found first) or "recent".',
                    constraints: [new Assert\Choice(choices: DeaddropSort::VALUES)],
                ),
                'lat' => new QueryParameter(schema: ['type' => 'number'], description: 'Position the "distance" sort measures from.', constraints: [new Assert\Range(min: -90, max: 90)]),
                'lng' => new QueryParameter(schema: ['type' => 'number'], constraints: [new Assert\Range(min: -180, max: 180)]),
            ],
        ),
        new GetCollection(
            uriTemplate: '/deaddrops/by-ids',
            name: 'deaddrop_summary_by_ids',
            description: 'The drops among these that the visitor may see, in this order: those of a spot of the map with several drops. At most 100.',
            paginationEnabled: false,
            provider: DeaddropSummaryProvider::class,
            parameters: [
                'ids' => new QueryParameter(
                    schema: ['type' => 'string', 'example' => '12,15,31'],
                    required: true,
                    constraints: [new Assert\NotBlank(), new Assert\Regex(pattern: '/^\d{1,10}(,\d{1,10}){0,99}$/', message: 'Expected up to 100 ids, separated by commas.')],
                ),
                'sort' => new QueryParameter(
                    schema: ['type' => 'string', 'enum' => DeaddropSort::VALUES],
                    description: 'Premium. "name", "distance" (with lat and lng), "found" (most found first) or "recent".',
                    constraints: [new Assert\Choice(choices: DeaddropSort::VALUES)],
                ),
                'lat' => new QueryParameter(schema: ['type' => 'number'], description: 'Position the "distance" sort measures from.', constraints: [new Assert\Range(min: -90, max: 90)]),
                'lng' => new QueryParameter(schema: ['type' => 'number'], constraints: [new Assert\Range(min: -180, max: 180)]),
            ],
        ),
        new GetCollection(
            uriTemplate: '/deaddrops/search',
            name: 'deaddrop_summary_search',
            description: 'Published drops whose name contains the query.',
            paginationEnabled: false,
            provider: DeaddropSummaryProvider::class,
            parameters: [
                'q' => new QueryParameter(
                    schema: ['type' => 'string', 'example' => 'bridge'],
                    required: true,
                    constraints: [new Assert\NotBlank(), new Assert\Length(min: 2, max: 100)],
                ),
                'sort' => new QueryParameter(
                    schema: ['type' => 'string', 'enum' => DeaddropSort::VALUES],
                    description: 'Premium. "name", "distance" (with lat and lng), "found" (most found first) or "recent".',
                    constraints: [new Assert\Choice(choices: DeaddropSort::VALUES)],
                ),
                'lat' => new QueryParameter(schema: ['type' => 'number'], description: 'Position the "distance" sort measures from.', constraints: [new Assert\Range(min: -90, max: 90)]),
                'lng' => new QueryParameter(schema: ['type' => 'number'], constraints: [new Assert\Range(min: -180, max: 180)]),
            ],
        ),
        new GetCollection(
            uriTemplate: '/me/deaddrops',
            name: 'deaddrop_summary_mine',
            description: 'The drops the user added, in one state.',
            paginationEnabled: false,
            security: 'is_granted("ROLE_USER")',
            provider: DeaddropSummaryProvider::class,
            parameters: [
                'state' => new QueryParameter(
                    schema: ['type' => 'string', 'enum' => ['draft', 'published', 'unpublished']],
                    required: true,
                    constraints: [new Assert\Choice(choices: ['draft', 'published', 'unpublished'])],
                ),
                'sort' => new QueryParameter(
                    schema: ['type' => 'string', 'enum' => DeaddropSort::VALUES],
                    description: 'Premium. "name", "distance" (with lat and lng), "found" (most found first) or "recent".',
                    constraints: [new Assert\Choice(choices: DeaddropSort::VALUES)],
                ),
                'lat' => new QueryParameter(schema: ['type' => 'number'], description: 'Position the "distance" sort measures from.', constraints: [new Assert\Range(min: -90, max: 90)]),
                'lng' => new QueryParameter(schema: ['type' => 'number'], constraints: [new Assert\Range(min: -180, max: 180)]),
            ],
        ),
        new GetCollection(
            uriTemplate: '/me/logbook',
            name: 'deaddrop_summary_logged',
            description: 'The drops the user wrote in the logbook of, with their latest entry.',
            paginationEnabled: false,
            security: 'is_granted("ROLE_USER")',
            provider: DeaddropSummaryProvider::class,
            parameters: [
                'sort' => new QueryParameter(
                    schema: ['type' => 'string', 'enum' => DeaddropSort::VALUES],
                    description: 'Premium. "name", "distance" (with lat and lng), "found" (most found first) or "recent".',
                    constraints: [new Assert\Choice(choices: DeaddropSort::VALUES)],
                ),
                'lat' => new QueryParameter(schema: ['type' => 'number'], description: 'Position the "distance" sort measures from.', constraints: [new Assert\Range(min: -90, max: 90)]),
                'lng' => new QueryParameter(schema: ['type' => 'number'], constraints: [new Assert\Range(min: -180, max: 180)]),
            ],
        ),
        new GetCollection(
            uriTemplate: '/lists/{id}/deaddrops',
            name: 'deaddrop_summary_list',
            description: 'Premium. The drops of a list, most recently added first.',
            paginationEnabled: false,
            security: 'is_granted("PREMIUM")',
            provider: DeaddropSummaryProvider::class,
            uriVariables: ['id'],
            parameters: [
                'sort' => new QueryParameter(
                    schema: ['type' => 'string', 'enum' => DeaddropSort::VALUES],
                    description: 'Premium. "name", "distance" (with lat and lng), "found" (most found first) or "recent".',
                    constraints: [new Assert\Choice(choices: DeaddropSort::VALUES)],
                ),
                'lat' => new QueryParameter(schema: ['type' => 'number'], description: 'Position the "distance" sort measures from.', constraints: [new Assert\Range(min: -90, max: 90)]),
                'lng' => new QueryParameter(schema: ['type' => 'number'], constraints: [new Assert\Range(min: -180, max: 180)]),
            ],
        ),
    ],
)]
final class DeaddropSummary
{
    #[ApiProperty(identifier: true)]
    public int $id;
    public string $name;
    public DropType $type;
    public DeaddropStatus $status;
    public DeaddropState $state;
    public ?string $countryCode = null;
    public float $latitude;
    public float $longitude;
    #[ApiProperty(description: 'False when the position was rounded to about 1 km (anonymous visitors, paid drops not unlocked).')]
    public bool $precise = false;
    #[ApiProperty(description: 'Paid drop: what it costs to unlock, in tokens. Null for a free drop.')]
    public ?int $tokenPrice = null;
    #[ApiProperty(description: 'A paid drop the visitor has not unlocked.')]
    public bool $locked = false;
    #[ApiProperty(description: 'Members only. The first picture of the drop.')]
    public ?string $coverUrl = null;
    public \DateTimeImmutable $createdAt;
    #[ApiProperty(description: 'How many times the drop was found.')]
    public int $foundCount = 0;
    #[ApiProperty(description: 'With lat and lng: distance from that position, in meters (from the approximate position when not precise).')]
    public ?int $distance = null;
    #[ApiProperty(description: 'In /me/logbook: what the user wrote last on this drop.')]
    public ?LogType $lastLogType = null;
    #[ApiProperty(description: 'In /me/logbook: the day of that visit.')]
    public ?\DateTimeImmutable $lastLogVisitedOn = null;
}
