<?php

namespace App\Repository;

use App\Entity\StationFee\StationFeePayment;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<StationFeePayment>
 */
class StationFeePaymentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, StationFeePayment::class);
    }

    /**
     * Payments of all members, newest first.
     *
     * @return StationFeePayment[]
     */
    public function findAllNewestFirst(): array
    {
        return $this->createQueryBuilder('payment')
            ->addSelect('feeMember', 'memberUser')
            ->join('payment.member', 'feeMember')
            ->join('feeMember.user', 'memberUser')
            ->orderBy('payment.paidAt', 'DESC')
            ->addOrderBy('payment.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function existsWithSource(string $source): bool
    {
        return $this->count(['source' => $source]) > 0;
    }
}
