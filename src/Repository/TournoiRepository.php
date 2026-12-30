<?php

namespace App\Repository;

use App\Entity\Tournoi;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @method Tournois|null find($id, $lockMode = null, $lockVersion = null)
 * @method Tournois|null findOneBy(array $criteria, array $orderBy = null)
 * @method Tournois[]    findAll()
 * @method Tournois[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class TournoiRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        // Tells Doctrine which entity this repository is for
        parent::__construct($registry, Tournoi::class);
    }

    /**
     * Find tournaments with optional filters and server-side pagination.
     *
     * @return array{items: Tournoi[], total: int}
     */
    public function findFilteredPaginated(
        ?string $search = null,
        ?string $sport = null,
        ?string $format = null,
        ?string $status = null,
        int $page = 1,
        int $limit = 12
    ): array {
        $qb = $this->createQueryBuilder('t');

        if ($search !== null && $search !== '') {
            $qb->andWhere('LOWER(t.nom) LIKE :search')
                ->setParameter('search', '%' . mb_strtolower($search) . '%');
        }

        if ($sport !== null && $sport !== '') {
            $qb->andWhere('t.sportType = :sport')
                ->setParameter('sport', $sport);
        }

        if ($format !== null && $format !== '') {
            $qb->andWhere('t.format = :format')
                ->setParameter('format', $format);
        }

        if ($status !== null && $status !== '') {
            $qb->andWhere('t.status = :status')
                ->setParameter('status', $status);
        }

        $countQb = clone $qb;
        $total = (int) $countQb
            ->select('COUNT(t.id)')
            ->getQuery()
            ->getSingleScalarResult();

        $items = $qb
            ->orderBy('t.start_date', 'DESC')
            ->addOrderBy('t.id', 'DESC')
            ->setFirstResult(max(0, ($page - 1) * $limit))
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return [
            'items' => $items,
            'total' => $total,
        ];
    }

    /**
     * Return distinct non-empty values for sportType, format, and status filters.
     *
     * @return array{sports: string[], formats: string[], statuses: string[]}
     */
    public function getFilterOptions(): array
    {
        $fetchDistinct = function (string $field): array {
            $rows = $this->createQueryBuilder('t')
                ->select("DISTINCT t.$field AS val")
                ->where("t.$field IS NOT NULL")
                ->andWhere("t.$field != ''")
                ->orderBy("t.$field", 'ASC')
                ->getQuery()
                ->getScalarResult();

            return array_values(array_map(static fn (array $r): string => (string) $r['val'], $rows));
        };

        return [
            'sports' => $fetchDistinct('sportType'),
            'formats' => $fetchDistinct('format'),
            'statuses' => $fetchDistinct('status'),
        ];
    }
}
