<?php

namespace App\Repository;

use App\Entity\PiPlan;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PiPlan>
 */
class PiPlanRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PiPlan::class);
    }

    /**
     * @return PiPlan[]
     */
    public function findForUser(User $user): array
    {
        return $this->findBy(['user' => $user], ['name' => 'ASC']);
    }

    public function findOneForUser(int $planId, User $user): ?PiPlan
    {
        return $this->findOneBy(['id' => $planId, 'user' => $user]);
    }
}
