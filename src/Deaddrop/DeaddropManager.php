<?php

namespace App\Deaddrop;

use App\Entity\Deaddrop;
use App\Entity\DeaddropImage;
use App\Entity\DeaddropReport;
use App\Entity\User;
use App\Event\LogbookSigned;
use App\Enum\DeaddropSource;
use App\Enum\DeaddropState;
use App\Enum\DeaddropStatus;
use App\Enum\ImageKind;
use App\Enum\LogType;
use App\Repository\DeaddropReportRepository;
use App\Storage\DeaddropImageStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Writes on drops, shared by the website and the API. Drops added here stay on deaddrops.me.
 */
final readonly class DeaddropManager
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DeaddropImageStorage $imageStorage,
        #[Target('deaddrop_creation')]
        private RateLimiterFactoryInterface $deaddropCreationLimiter,
        #[Target('deaddrop_report')]
        private RateLimiterFactoryInterface $deaddropReportLimiter,
        private EventDispatcherInterface $eventDispatcher,
        private DeaddropReportRepository $reportRepository,
    ) {
    }

    /**
     * @param array<value-of<ImageKind>, string> $pictures raw image contents, by kind
     *
     * @throws RateLimitExceededException
     * @throws \App\Storage\InvalidImageException
     */
    public function create(NewDeaddrop $data, User $author, array $pictures = []): Deaddrop
    {
        $this->throttle($this->deaddropCreationLimiter, $author);

        $deaddrop = (new Deaddrop())
            ->setSource(DeaddropSource::Local)
            ->setName(trim($data->name))
            ->setType($data->type ?? throw new \InvalidArgumentException('A type is required.'))
            ->setSizeMb($data->sizeMb)
            ->setLatitude($data->latitude ?? throw new \InvalidArgumentException('A latitude is required.'))
            ->setLongitude($data->longitude ?? throw new \InvalidArgumentException('A longitude is required.'))
            ->setAddress($this->nullIfBlank($data->address))
            ->setCountryCode($this->nullIfBlank($data->countryCode))
            ->setAbout($this->nullIfBlank($data->about))
            ->setAuthor($author)
            ->setState($data->state)
            ->setStatus(DeaddropStatus::Working);

        $stored = [];
        try {
            foreach ($pictures as $kind => $bytes) {
                $filename = $this->imageStorage->store($bytes);
                $stored[] = $filename;
                $deaddrop->addImage(new DeaddropImage(ImageKind::from($kind), $filename));
            }

            $this->entityManager->persist($deaddrop);
            $this->entityManager->persist(new DeaddropReport($deaddrop, LogType::Added, $author));
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            foreach ($stored as $filename) {
                $this->imageStorage->remove($filename);
            }

            throw $e;
        }

        return $deaddrop;
    }

    /**
     * Writes an entry in the logbook of a drop. Every entry but a note updates the status of the drop,
     * unless the drop got a newer status than the day of the visit.
     *
     * @param string|null $photo raw image contents
     *
     * @throws RateLimitExceededException
     * @throws \App\Storage\InvalidImageException
     */
    public function log(Deaddrop $deaddrop, LogType $type, User $author, ?string $comment = null, ?\DateTimeImmutable $visitedOn = null, ?string $photo = null): DeaddropReport
    {
        if (!\in_array($type, LogType::writable(), true)) {
            throw new \InvalidArgumentException(\sprintf('A visitor cannot write a "%s" entry.', $type->value));
        }

        $this->throttle($this->deaddropReportLimiter, $author);

        $report = new DeaddropReport($deaddrop, $type, $author, $this->nullIfBlank($comment), visitedOn: $visitedOn);
        $this->applyStatus($deaddrop, $report);

        $filename = null === $photo ? null : $this->imageStorage->store($photo);
        $report->setPhoto($filename);

        try {
            $this->entityManager->persist($report);
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            if (null !== $filename) {
                $this->imageStorage->remove($filename);
            }

            throw $e;
        }

        $this->eventDispatcher->dispatch(new LogbookSigned($report));

        return $report;
    }

    /**
     * Changes an entry, for its author. The status of the drop follows.
     *
     * @param string|null $photo raw image contents of a new picture, which replaces the current one
     *
     * @throws RateLimitExceededException
     * @throws \App\Storage\InvalidImageException
     * @throws \DomainException           when the entry cannot be changed
     */
    public function editEntry(DeaddropReport $report, LogType $type, ?string $comment = null, ?\DateTimeImmutable $visitedOn = null, ?string $photo = null, bool $removePhoto = false): void
    {
        if (LogType::Added === $report->getType() || !\in_array($type, LogType::writable(), true)) {
            throw new \DomainException('This entry cannot be changed.');
        }
        if ($report->isHidden()) {
            throw new \DomainException('This entry is hidden while the moderators review it.');
        }

        $this->throttle($this->deaddropReportLimiter, $report->getAuthor() ?? throw new \DomainException('This entry has no author.'));
        $filename = null === $photo ? null : $this->imageStorage->store($photo);

        $deaddrop = $report->getDeaddrop();
        $saidTheStatus = $this->saysTheStatus($report);
        $previousPhoto = $report->getOriginalPhoto();

        $report->edit($type, $this->nullIfBlank($comment), $visitedOn);
        if (null !== $filename || $removePhoto) {
            $report->setPhoto($filename);
        }

        try {
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            if (null !== $filename) {
                $this->imageStorage->remove($filename);
            }

            throw $e;
        }

        if ($saidTheStatus) {
            $this->restoreStatus($deaddrop);
        } else {
            $this->applyStatus($deaddrop, $report);
        }
        $this->entityManager->flush();

        if (null !== $previousPhoto && $previousPhoto !== $report->getOriginalPhoto()) {
            $this->imageStorage->remove($previousPhoto);
        }
    }

    /**
     * Removes an entry and its picture, for its author. The status of the drop goes back to what the others say.
     *
     * @throws \DomainException when the entry cannot be removed
     */
    public function deleteEntry(DeaddropReport $report): void
    {
        if (LogType::Added === $report->getType()) {
            throw new \DomainException('This entry cannot be removed.');
        }

        $deaddrop = $report->getDeaddrop();
        $saidTheStatus = $this->saysTheStatus($report);
        $photo = $report->getOriginalPhoto();

        $this->entityManager->remove($report);
        $this->entityManager->flush();

        if ($saidTheStatus) {
            $this->restoreStatus($deaddrop);
            $this->entityManager->flush();
        }
        if (null !== $photo) {
            $this->imageStorage->remove($photo);
        }
    }

    /**
     * Publishes or hides a drop of its owner.
     */
    public function changeState(Deaddrop $deaddrop, DeaddropState $state): void
    {
        if ($deaddrop->getState() === $state) {
            return;
        }
        if (!$deaddrop->getState()->canBecome($state)) {
            throw new \DomainException(\sprintf('A %s drop cannot become %s.', strtolower($deaddrop->getState()->label()), strtolower($state->label())));
        }

        $deaddrop->setState($state)->touch();
        $this->entityManager->flush();
    }

    /** A note says nothing of the status, and neither does an entry older than what is already known. */
    private function applyStatus(Deaddrop $deaddrop, DeaddropReport $report): void
    {
        $status = $report->getStatus();
        $known = $deaddrop->getStatusUpdatedAt()?->setTime(0, 0);
        if (null !== $status && (null === $known || $report->getVisitedOn() >= $known)) {
            $deaddrop->setStatus($status, $report->getStatusDate())->touch();
        }
    }

    /** Whether the current status of the drop comes from this entry (and not from a newer one, or from its source). */
    private function saysTheStatus(DeaddropReport $report): bool
    {
        return $report->getStatus() === $report->getDeaddrop()->getStatus()
            && $report->getDeaddrop()->getStatusUpdatedAt()?->format('Y-m-d') === $report->getVisitedOn()->format('Y-m-d');
    }

    private function restoreStatus(Deaddrop $deaddrop): void
    {
        $latest = $this->reportRepository->findLatestStatusEntry($deaddrop);
        $status = $latest?->getStatus();
        if (null === $status) {
            $deaddrop->resetStatus()->touch();
        } else {
            $deaddrop->setStatus($status, $latest->getStatusDate())->touch();
        }
    }

    private function throttle(RateLimiterFactoryInterface $factory, User $user): void
    {
        $limit = $factory->create('user-'.$user->getId())->consume();
        if (!$limit->isAccepted()) {
            throw new RateLimitExceededException($limit->getRetryAfter());
        }
    }

    private function nullIfBlank(?string $value): ?string
    {
        $value = null === $value ? null : trim($value);

        return '' === $value ? null : $value;
    }
}
