<?php

namespace App\ApiResource;

use App\Enum\LogType;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * An entry of the logbook of a drop, when written or changed.
 */
final class ReportInput
{
    #[Assert\NotNull(message: 'Tell what happened.')]
    #[Assert\Choice(callback: [LogType::class, 'writable'], message: 'Choose what happened.')]
    public ?LogType $type = null;

    #[Assert\Length(max: 1000)]
    #[Assert\When(
        expression: 'this.type === enum("App\\\\Enum\\\\LogType::Note")',
        constraints: [new Assert\NotBlank(message: 'Write a message for your note.', normalizer: 'trim')],
    )]
    public ?string $comment = null;

    /** The day of the visit, today when not given. */
    #[Assert\LessThanOrEqual('today', message: 'The visit cannot be in the future.')]
    #[Assert\GreaterThanOrEqual('2010-01-01', message: 'Dead drops did not exist yet.')]
    public ?\DateTimeImmutable $visitedOn = null;

    /** Multipart only: a picture of the visit. */
    #[Assert\Image(maxSize: '8M', mimeTypes: ['image/jpeg', 'image/png', 'image/webp', 'image/heic'], maxPixels: 40_000_000, detectCorrupted: true)]
    public ?File $photo = null;

    /** When changing an entry: "1" takes its picture away. */
    #[Assert\Choice(choices: ['1'])]
    public ?string $removePhoto = null;
}
