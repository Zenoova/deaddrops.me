<?php

namespace App\Entity;

use App\Enum\DeaddropStatus;
use App\Enum\LogType;
use App\Repository\DeaddropReportRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An entry of the logbook of a drop: someone found it, could not find it, saw it dead, or left a note.
 */
#[ORM\Entity(repositoryClass: DeaddropReportRepository::class)]
#[ORM\Index(name: 'idx_report_deaddrop_visited', fields: ['deaddrop', 'visitedOn'])]
class DeaddropReport
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Deaddrop $deaddrop;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $author;

    #[ORM\Column(length: 20, enumType: LogType::class)]
    private LogType $type;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $comment;

    /** The day of the visit, which can be before the day the entry was written. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $visitedOn;

    /** File name of the picture taken during the visit, in the drop picture storage. */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $photo = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** When its comment and picture were hidden, after reports from members or by a moderator. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $hiddenAt = null;

    public function __construct(Deaddrop $deaddrop, LogType $type, ?User $author = null, ?string $comment = null, ?\DateTimeImmutable $createdAt = null, ?\DateTimeImmutable $visitedOn = null)
    {
        $this->deaddrop = $deaddrop;
        $this->type = $type;
        $this->author = $author;
        $this->comment = $comment;
        $this->createdAt = $createdAt ?? new \DateTimeImmutable();
        $this->visitedOn = ($visitedOn ?? $this->createdAt)->setTime(0, 0);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDeaddrop(): Deaddrop
    {
        return $this->deaddrop;
    }

    public function getAuthor(): ?User
    {
        return $this->author;
    }

    public function getType(): LogType
    {
        return $this->type;
    }

    /**
     * The status this entry gave to the drop, null for a note.
     */
    public function getStatus(): ?DeaddropStatus
    {
        return $this->type->status();
    }

    /**
     * The comment, unless it was hidden by moderation.
     */
    public function getComment(): ?string
    {
        return null === $this->hiddenAt ? $this->comment : null;
    }

    /**
     * The comment as written, for the moderators.
     */
    public function getOriginalComment(): ?string
    {
        return $this->comment;
    }

    public function getVisitedOn(): \DateTimeImmutable
    {
        return $this->visitedOn;
    }

    /**
     * What its author changes afterwards. The day is kept when none is given.
     */
    public function edit(LogType $type, ?string $comment, ?\DateTimeImmutable $visitedOn = null): void
    {
        $this->type = $type;
        $this->comment = $comment;
        if (null !== $visitedOn) {
            $this->visitedOn = $visitedOn->setTime(0, 0);
        }
    }

    /**
     * When what this entry says of the drop dates from: now for a visit written down the same day, the day of an older
     * visit.
     */
    public function getStatusDate(): \DateTimeImmutable
    {
        return $this->visitedOn == $this->createdAt->setTime(0, 0) ? $this->createdAt : $this->visitedOn;
    }

    /**
     * The picture, unless it was hidden by moderation.
     */
    public function getPhoto(): ?string
    {
        return null === $this->hiddenAt ? $this->photo : null;
    }

    /**
     * The picture as posted, for the moderators and the storage clean-up.
     */
    public function getOriginalPhoto(): ?string
    {
        return $this->photo;
    }

    public function setPhoto(?string $photo): static
    {
        $this->photo = $photo;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getHiddenAt(): ?\DateTimeImmutable
    {
        return $this->hiddenAt;
    }

    public function isHidden(): bool
    {
        return null !== $this->hiddenAt;
    }

    /**
     * Hides the comment and the picture; the visit itself still counts.
     */
    public function hide(): void
    {
        $this->hiddenAt ??= new \DateTimeImmutable();
    }

    public function unhide(): void
    {
        $this->hiddenAt = null;
    }

    /**
     * Removes the comment and the picture for good, after a moderator's review.
     */
    public function removeContent(): void
    {
        $this->comment = null;
        $this->photo = null;
        $this->hiddenAt = null;
    }
}
