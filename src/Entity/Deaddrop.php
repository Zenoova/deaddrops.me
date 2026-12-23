<?php

namespace App\Entity;

use App\Enum\DeaddropSource;
use App\Enum\DeaddropState;
use App\Enum\DeaddropStatus;
use App\Enum\DropType;
use App\Repository\DeaddropRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: DeaddropRepository::class)]
#[ORM\Index(name: 'idx_deaddrop_coordinates', fields: ['latitude', 'longitude'])]
#[ORM\Index(name: 'idx_deaddrop_country', fields: ['countryCode'])]
#[ORM\Index(name: 'idx_deaddrop_author_state', fields: ['author', 'state'])]
#[ORM\UniqueConstraint(name: 'uniq_deaddrop_source_external', fields: ['source', 'externalId'])]
class Deaddrop
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20, enumType: DeaddropSource::class)]
    private DeaddropSource $source = DeaddropSource::Local;

    /** Identifier on the source website (deaddrops.com), null for local drops. */
    #[ORM\Column(nullable: true)]
    private ?int $externalId = null;

    #[ORM\Column(length: 120)]
    private string $name = '';

    #[ORM\Column(length: 20, enumType: DropType::class)]
    private DropType $type = DropType::Usb;

    /** Capacity in megabytes. */
    #[ORM\Column(nullable: true)]
    private ?int $sizeMb = null;

    #[ORM\Column]
    private float $latitude = 0.0;

    #[ORM\Column]
    private float $longitude = 0.0;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $address = null;

    #[ORM\Column(length: 2, nullable: true)]
    private ?string $countryCode = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $about = null;

    #[ORM\Column(length: 20, enumType: DeaddropStatus::class)]
    private DeaddropStatus $status = DeaddropStatus::Unconfirmed;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $statusUpdatedAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $author = null;

    #[ORM\Column(length: 20, enumType: DeaddropState::class, options: ['default' => 'published'])]
    private DeaddropState $state = DeaddropState::Published;

    /** Paid drop: the tokens it costs to see it. Null for a free drop. */
    #[ORM\Column(nullable: true)]
    private ?int $tokenPrice = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** @var Collection<int, DeaddropImage> */
    #[ORM\OneToMany(targetEntity: DeaddropImage::class, mappedBy: 'deaddrop', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['kind' => 'ASC', 'id' => 'ASC'])]
    private Collection $images;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
        $this->images = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSource(): DeaddropSource
    {
        return $this->source;
    }

    public function setSource(DeaddropSource $source): static
    {
        $this->source = $source;

        return $this;
    }

    public function getExternalId(): ?int
    {
        return $this->externalId;
    }

    public function setExternalId(?int $externalId): static
    {
        $this->externalId = $externalId;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getType(): DropType
    {
        return $this->type;
    }

    public function setType(DropType $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function getSizeMb(): ?int
    {
        return $this->sizeMb;
    }

    public function setSizeMb(?int $sizeMb): static
    {
        $this->sizeMb = $sizeMb;

        return $this;
    }

    public function getLatitude(): float
    {
        return $this->latitude;
    }

    public function setLatitude(float $latitude): static
    {
        $this->latitude = $latitude;

        return $this;
    }

    public function getLongitude(): float
    {
        return $this->longitude;
    }

    public function setLongitude(float $longitude): static
    {
        $this->longitude = $longitude;

        return $this;
    }

    public function getAddress(): ?string
    {
        return $this->address;
    }

    public function setAddress(?string $address): static
    {
        $this->address = $address;

        return $this;
    }

    public function getCountryCode(): ?string
    {
        return $this->countryCode;
    }

    public function setCountryCode(?string $countryCode): static
    {
        $this->countryCode = null === $countryCode ? null : strtoupper($countryCode);

        return $this;
    }

    public function getAbout(): ?string
    {
        return $this->about;
    }

    public function setAbout(?string $about): static
    {
        $this->about = $about;

        return $this;
    }

    public function getStatus(): DeaddropStatus
    {
        return $this->status;
    }

    public function setStatus(DeaddropStatus $status, ?\DateTimeImmutable $at = null): static
    {
        $this->status = $status;
        $this->statusUpdatedAt = $at ?? new \DateTimeImmutable();

        return $this;
    }

    /**
     * Forgets a status that no logbook entry backs any more: the drop is presumed working, and the next
     * synchronization with its source tells it again.
     */
    public function resetStatus(): static
    {
        $this->status = DeaddropStatus::Working;
        $this->statusUpdatedAt = null;

        return $this;
    }

    public function getStatusUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->statusUpdatedAt;
    }

    public function getAuthor(): ?User
    {
        return $this->author;
    }

    public function setAuthor(?User $author): static
    {
        $this->author = $author;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function touch(): static
    {
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    /**
     * @return Collection<int, DeaddropImage>
     */
    public function getImages(): Collection
    {
        return $this->images;
    }

    public function addImage(DeaddropImage $image): static
    {
        if (!$this->images->contains($image)) {
            $this->images->add($image);
            $image->setDeaddrop($this);
        }

        return $this;
    }

    public function removeImage(DeaddropImage $image): static
    {
        $this->images->removeElement($image);

        return $this;
    }

    public function getState(): DeaddropState
    {
        return $this->state;
    }

    public function setState(DeaddropState $state): static
    {
        $this->state = $state;

        return $this;
    }

    public function getTokenPrice(): ?int
    {
        return $this->tokenPrice;
    }

    public function setTokenPrice(?int $tokenPrice): static
    {
        $this->tokenPrice = $tokenPrice;

        return $this;
    }

    public function isPaid(): bool
    {
        return null !== $this->tokenPrice;
    }

    /**
     * Published drops are seen by everyone, the others only by their owner.
     */
    public function isVisibleTo(?User $user): bool
    {
        return DeaddropState::Published === $this->state || (null !== $user && $user === $this->author);
    }
}
