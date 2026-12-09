<?php

namespace App\Repository;

use App\Entity\StationFee\StationFeeRate;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<StationFeeRate>
 */
class StationFeeRateRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, StationFeeRate::class);
    }

    /**
     * @return StationFeeRate[] oldest first
     */
    public function findAllOrdered(): array
    {
        return $this->findBy([], ['validFrom' => 'ASC']);
    }

    public function findOneByValidFrom(\DateTimeImmutable $month): ?StationFeeRate
    {
        return $this->findOneBy(['validFrom' => $month]);
    }
}
