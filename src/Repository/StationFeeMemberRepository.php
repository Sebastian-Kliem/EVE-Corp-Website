<?php

namespace App\Repository;

use App\Entity\StationFee\StationFeeMember;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<StationFeeMember>
 */
class StationFeeMemberRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, StationFeeMember::class);
    }

    /**
     * Members with their user and pauses, sorted by name.
     *
     * @return StationFeeMember[]
     */
    public function findAllOrderedByName(): array
    {
        return $this->createQueryBuilder('feeMember')
            ->addSelect('memberUser', 'pause')
            ->join('feeMember.user', 'memberUser')
            ->leftJoin('feeMember.pauses', 'pause')
            ->orderBy('memberUser.username', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
