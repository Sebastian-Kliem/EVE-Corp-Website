<?php

namespace App\Service;

use App\Entity\PerformanceExclusion;
use App\Entity\PerformanceLedgerSnapshot;
use App\Entity\PerformanceManualEntry;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;

/**
 * Persists the per-user base ledger (refreshed after each asset sync) and applies user adjustments on read.
 */
class PerformanceLedgerStore
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private readonly PerformanceEngine $performanceEngine,
        private readonly PerformanceLedgerAdjuster $ledgerAdjuster,
        private readonly ManagerRegistry $doctrine,
        private readonly LoggerInterface $logger
    ) {}

    /**
     * @return array{ledger: array, calculatedAt: string}
     */
    public function get(User $user): array
    {
        // Only calculated synchronously for users that have never been refreshed by the cron
        $snapshot = $this->_findSnapshot($user) ?? $this->refresh($user);

        $exclusions = $this->entityManager->getRepository(PerformanceExclusion::class)->findBy(['user' => $user]);
        $manualEntries = $this->entityManager->getRepository(PerformanceManualEntry::class)->createQueryBuilder('m')
            ->where('m.user = :user')
            ->andWhere('m.date >= :start')
            ->setParameter('user', $user)
            ->setParameter('start', $snapshot->getRangeStart())
            ->getQuery()
            ->getResult();

        return [
            'ledger' => $this->ledgerAdjuster->apply(
                $snapshot->getLedger(),
                $snapshot->getRangeStart()->format('Y-m-d'),
                $exclusions,
                $manualEntries
            ),
            'calculatedAt' => $snapshot->getCalculatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    public function refresh(User $user): PerformanceLedgerSnapshot
    {
        $baseLedger = $this->performanceEngine->calculateBaseLedger($user);

        $snapshot = $this->_findSnapshot($user) ?? (new PerformanceLedgerSnapshot())->setUser($user);
        $snapshot->setLedger($baseLedger['ledger']);
        $snapshot->setRangeStart(new \DateTimeImmutable($baseLedger['rangeStart']));
        $snapshot->setCalculatedAt(new \DateTimeImmutable());

        $this->entityManager->persist($snapshot);
        $this->entityManager->flush();

        return $snapshot;
    }

    /**
     * Recalculates the stored ledgers of the given users; a failure is logged and does not stop the others.
     *
     * @param int[] $userIds
     */
    public function refreshUsers(array $userIds): void
    {
        foreach ($userIds as $userId) {
            try {
                $user = $this->entityManager->find(User::class, $userId);
                if ($user !== null) {
                    $this->refresh($user);
                }
            } catch (\Exception $e) {
                $this->logger->error(sprintf('[Cron] Failed to refresh performance ledger for user %d: %s', $userId, $e->getMessage()));
                $this->_ensureEntityManagerOpen();
            }
        }
    }

    private function _ensureEntityManagerOpen(): void
    {
        if ($this->entityManager->isOpen()) {
            return;
        }

        $entityManager = $this->doctrine->resetManager();
        if (!$entityManager instanceof EntityManagerInterface) {
            throw new \LogicException('Default Doctrine manager is not an ORM EntityManager.');
        }
        $this->entityManager = $entityManager;
    }

    private function _findSnapshot(User $user): ?PerformanceLedgerSnapshot
    {
        return $this->entityManager->getRepository(PerformanceLedgerSnapshot::class)->findOneBy(['user' => $user]);
    }
}
