<?php

namespace App\Repository;

use App\Entity\Deaddrop;
use App\Entity\DeaddropReport;
use App\Entity\LogbookFlag;
use App\Entity\User;
use App\Entity\UserBlock;
use App\Enum\DeaddropState;
use App\Enum\LogType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DeaddropReport>
 */
class DeaddropReportRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DeaddropReport::class);
    }

    /**
     * The latest entries of a drop. For a member, without the entries of the members they blocked and those they
     * reported.
     *
     * @return list<DeaddropReport>
     */
    public function findLatestFor(Deaddrop $deaddrop, int $limit = 20, ?User $viewer = null): array
    {
        $qb = $this->createQueryBuilder('r')
            ->addSelect('a')
            ->leftJoin('r.author', 'a')
            ->where('r.deaddrop = :deaddrop')
            ->setParameter('deaddrop', $deaddrop)
            ->orderBy('r.visitedOn', 'DESC')
            ->addOrderBy('r.createdAt', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->setMaxResults($limit);
        if (null !== $viewer) {
            $qb->andWhere(\sprintf('a.id IS NULL OR a.id NOT IN (SELECT IDENTITY(ub.blocked) FROM %s ub WHERE ub.blocker = :viewer)', UserBlock::class))
                ->andWhere(\sprintf('r.id NOT IN (SELECT IDENTITY(lf.entry) FROM %s lf WHERE lf.reporter = :viewer)', LogbookFlag::class))
                ->setParameter('viewer', $viewer);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * The entry that says the latest status of a drop: any but a note.
     */
    public function findLatestStatusEntry(Deaddrop $deaddrop): ?DeaddropReport
    {
        return $this->createQueryBuilder('r')
            ->where('r.deaddrop = :deaddrop')
            ->andWhere('r.type != :note')
            ->setParameter('deaddrop', $deaddrop)
            ->setParameter('note', LogType::Note)
            ->orderBy('r.visitedOn', 'DESC')
            ->addOrderBy('r.createdAt', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Where a member stands on drops: "found" when they found it once, otherwise "not_found" when they looked for it
     * in vain. Drops they never logged are left out.
     *
     * @param list<int> $deaddropIds
     *
     * @return array<int, string> "found" or "not_found" by drop id
     */
    public function progressOf(User $user, array $deaddropIds): array
    {
        if ([] === $deaddropIds) {
            return [];
        }

        $rows = $this->createQueryBuilder('r')
            ->select('IDENTITY(r.deaddrop) AS deaddropId', 'r.type AS type')
            ->where('r.author = :user')
            ->andWhere('r.type IN (:types)')
            ->andWhere('r.deaddrop IN (:ids)')
            ->setParameter('user', $user)
            ->setParameter('types', [LogType::Found, LogType::NotFound])
            ->setParameter('ids', $deaddropIds)
            ->getQuery()
            ->getArrayResult();

        $progress = [];
        foreach ($rows as $row) {
            $id = (int) $row['deaddropId'];
            if (LogType::Found === $row['type']) {
                $progress[$id] = 'found';
            } else {
                $progress[$id] ??= 'not_found';
            }
        }

        return $progress;
    }

    /**
     * Counts the entries of a drop, of one type only when given.
     */
    public function countFor(Deaddrop $deaddrop, ?LogType $type = null): int
    {
        $qb = $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->where('r.deaddrop = :deaddrop')
            ->setParameter('deaddrop', $deaddrop);

        if (null !== $type) {
            $qb->andWhere('r.type = :type')->setParameter('type', $type);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public function hasAnyFor(Deaddrop $deaddrop): bool
    {
        return null !== $this->createQueryBuilder('r')
            ->select('r.id')
            ->where('r.deaddrop = :deaddrop')
            ->setParameter('deaddrop', $deaddrop)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Number of different drops a user logged, with one type of entry when given.
     */
    public function countDeaddropsLoggedBy(User $user, ?LogType $type = null): int
    {
        $qb = $this->createQueryBuilder('r')
            ->select('COUNT(DISTINCT IDENTITY(r.deaddrop))')
            ->where('r.author = :user')
            ->setParameter('user', $user);
        if (null !== $type) {
            $qb->andWhere('r.type = :type')->setParameter('type', $type);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * The latest entry of a user on each drop they logged, latest visits first.
     *
     * @return list<DeaddropReport>
     */
    public function findLatestPerDeaddropBy(User $user, int $limit = 100): array
    {
        $entries = $this->createQueryBuilder('r')
            ->addSelect('d')
            ->join('r.deaddrop', 'd')
            ->where('r.author = :user')
            ->andWhere('r.type != :added')
            ->setParameter('user', $user)
            ->setParameter('added', LogType::Added)
            ->orderBy('r.visitedOn', 'DESC')
            ->addOrderBy('r.createdAt', 'DESC')
            ->setMaxResults($limit * 5)
            ->getQuery()
            ->getResult();

        $latest = [];
        foreach ($entries as $entry) {
            $latest[$entry->getDeaddrop()->getId()] ??= $entry;
        }

        return \array_slice(array_values($latest), 0, $limit);
    }

    /**
     * The latest entries written by some users, for the activity feed.
     *
     * @param list<int> $authorIds
     *
     * @return list<DeaddropReport>
     */
    public function findLatestByAuthors(array $authorIds, int $limit = 50): array
    {
        if ([] === $authorIds) {
            return [];
        }

        return $this->createQueryBuilder('r')
            ->addSelect('d', 'a')
            ->join('r.deaddrop', 'd')
            ->join('r.author', 'a')
            ->where('a.id IN (:authors)')
            ->andWhere('d.state = :published')
            ->setParameter('authors', $authorIds)
            ->setParameter('published', DeaddropState::Published->value)
            ->orderBy('r.createdAt', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * How many times each drop was found.
     *
     * @param list<int> $deaddropIds
     *
     * @return array<int, int> found entries by drop id (drops never found are left out)
     */
    public function countFoundByDeaddrops(array $deaddropIds): array
    {
        if ([] === $deaddropIds) {
            return [];
        }

        $rows = $this->createQueryBuilder('r')
            ->select('IDENTITY(r.deaddrop) AS deaddrop', 'COUNT(r.id) AS total')
            ->where('r.deaddrop IN (:ids)')
            ->andWhere('r.type = :found')
            ->setParameter('ids', $deaddropIds)
            ->setParameter('found', LogType::Found)
            ->groupBy('r.deaddrop')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['deaddrop']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * The logbook entries of a user since a day, for their statistics: day of the visit and type.
     *
     * @return list<array{visitedOn: \DateTimeImmutable, type: LogType}>
     */
    public function findVisitsBy(User $user, \DateTimeImmutable $from): array
    {
        return $this->createQueryBuilder('r')
            ->select('r.visitedOn', 'r.type')
            ->where('r.author = :user')
            ->andWhere('r.visitedOn >= :from')
            ->setParameter('user', $user)
            ->setParameter('from', $from->setTime(0, 0))
            ->orderBy('r.visitedOn', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return array<string, int> number of entries by type value, over all time
     */
    public function countByTypeFor(User $user): array
    {
        $rows = $this->createQueryBuilder('r')
            ->select('r.type', 'COUNT(r.id) AS total')
            ->where('r.author = :user')
            ->setParameter('user', $user)
            ->groupBy('r.type')
            ->getQuery()
            ->getResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[$row['type'] instanceof LogType ? $row['type']->value : (string) $row['type']] = (int) $row['total'];
        }

        return $counts;
    }
}
