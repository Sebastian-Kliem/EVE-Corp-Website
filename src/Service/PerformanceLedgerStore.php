<?php

namespace App\Service;

use App\Entity\PerformanceExclusion;
use App\Entity\PerformanceLedgerArchiveEntry;
use App\Entity\PerformanceLedgerSnapshot;
use App\Entity\PerformanceManualEntry;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;

/**
 * Persists the per-user base ledger (refreshed after each asset sync) and applies user adjustments on read.
 * Completed days are archived with the values at that time, so older days keep their value when prices change.
 */
class PerformanceLedgerStore
{
    private const SNAPSHOT_RANGE_DAYS = 90;
    // Completed days are frozen after this delay, late ESI data (mining ledger, contracts) is in by then
    private const ARCHIVE_DELAY_DAYS = 3;
    // The engine clamps this to the earliest tracked data
    private const ARCHIVE_HISTORY_START = '2000-01-01';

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

        return [
            'ledger' => $this->_buildAdjustedLedger($user, $snapshot, $snapshot->getRangeStart(), $this->_today()),
            'calculatedAt' => $snapshot->getCalculatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    /**
     * Adjusted ledger of any period: archived days with their frozen values, newer days from the stored snapshot.
     *
     * @return array<string, array> [Y-m-d] => day data, sorted descending by date
     */
    public function getLedgerForRange(User $user, \DateTimeImmutable $fromDate, \DateTimeImmutable $toDate): array
    {
        $snapshot = $this->_findSnapshot($user) ?? $this->refresh($user);

        return $this->_buildAdjustedLedger($user, $snapshot, $fromDate->setTime(0, 0), $toDate->setTime(0, 0));
    }

    /**
     * Earliest day covered by the archive or the stored snapshot.
     */
    public function getFirstLedgerDate(User $user): ?\DateTimeImmutable
    {
        $firstArchivedDate = $this->entityManager->getConnection()->fetchOne(
            'SELECT MIN(date) FROM performance_ledger_archive_entry WHERE user_id = ?',
            [(int)$user->getId()]
        );
        if ($firstArchivedDate) {
            return new \DateTimeImmutable((string)$firstArchivedDate);
        }

        return $this->_findSnapshot($user)?->getRangeStart();
    }

    /**
     * @param \DateTimeImmutable|null $reopenFrom archived days from this date on are discarded and archived again (base data changed)
     */
    public function refresh(User $user, ?\DateTimeImmutable $reopenFrom = null): PerformanceLedgerSnapshot
    {
        $snapshot = $this->_findSnapshot($user) ?? (new PerformanceLedgerSnapshot())->setUser($user);
        $defaultStart = $this->_today()->modify(sprintf('-%d days', self::SNAPSHOT_RANGE_DAYS));
        $archiveStart = $this->_resolveArchiveStart($snapshot, $reopenFrom);

        $baseLedger = $this->performanceEngine->calculateBaseLedger($user, min($archiveStart, $defaultStart));

        $this->entityManager->wrapInTransaction(function () use ($user, $snapshot, $baseLedger, $archiveStart, $defaultStart): void {
            $this->_archiveCompletedDays($user, $snapshot, $baseLedger['ledger'], $archiveStart);

            $defaultStartStr = $defaultStart->format('Y-m-d');
            $snapshot->setLedger($this->_filterLedger($baseLedger['ledger'], $defaultStartStr, null));
            $snapshot->setRangeStart(new \DateTimeImmutable(max($baseLedger['rangeStart'], $defaultStartStr)));
            $snapshot->setCalculatedAt(new \DateTimeImmutable());

            $this->entityManager->persist($snapshot);
            $this->entityManager->flush();
        });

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

    /**
     * First day that still has to be archived; a reopen discards the archive from that day on.
     */
    private function _resolveArchiveStart(PerformanceLedgerSnapshot $snapshot, ?\DateTimeImmutable $reopenFrom): \DateTimeImmutable
    {
        $archivedUntil = $snapshot->getArchivedUntil();
        if ($archivedUntil === null) {
            return new \DateTimeImmutable(self::ARCHIVE_HISTORY_START);
        }

        if ($reopenFrom !== null && $reopenFrom->setTime(0, 0) <= $archivedUntil) {
            return $reopenFrom->setTime(0, 0);
        }

        return $archivedUntil->modify('+1 day');
    }

    /**
     * @param array<string, array> $ledger base ledger including all days from $archiveStart on
     */
    private function _archiveCompletedDays(User $user, PerformanceLedgerSnapshot $snapshot, array $ledger, \DateTimeImmutable $archiveStart): void
    {
        $archiveUntil = $this->_today()->modify(sprintf('-%d days', self::ARCHIVE_DELAY_DAYS));
        if ($archiveStart > $archiveUntil) {
            return;
        }

        $archiveRepository = $this->entityManager->getRepository(PerformanceLedgerArchiveEntry::class);
        if ($snapshot->getArchivedUntil() !== null && $archiveStart <= $snapshot->getArchivedUntil()) {
            $archiveRepository->deleteFrom($user, $archiveStart);
        }

        $archiveRepository->insertLedgerDays(
            $user,
            $this->_filterLedger($ledger, $archiveStart->format('Y-m-d'), $archiveUntil->format('Y-m-d'))
        );
        $snapshot->setArchivedUntil($archiveUntil);
    }

    /**
     * @return array<string, array>
     */
    private function _buildAdjustedLedger(User $user, PerformanceLedgerSnapshot $snapshot, \DateTimeImmutable $fromDate, \DateTimeImmutable $toDate): array
    {
        $fromStr = $fromDate->format('Y-m-d');
        $toStr = $toDate->format('Y-m-d');
        $archivedUntil = $snapshot->getArchivedUntil();

        $baseLedger = [];
        if ($archivedUntil !== null && $fromDate <= $archivedUntil) {
            $archiveRepository = $this->entityManager->getRepository(PerformanceLedgerArchiveEntry::class);
            $baseLedger = $archiveRepository->loadLedger($user, $fromDate, min($toDate, $archivedUntil));
        }

        $liveFromStr = $archivedUntil !== null ? max($fromStr, $archivedUntil->modify('+1 day')->format('Y-m-d')) : $fromStr;
        foreach ($this->_filterLedger($snapshot->getLedger(), $liveFromStr, $toStr) as $dateStr => $dayData) {
            $baseLedger[$dateStr] = $dayData;
        }

        $exclusions = $this->entityManager->getRepository(PerformanceExclusion::class)->createQueryBuilder('e')
            ->where('e.user = :user')
            ->andWhere('e.date >= :start')
            ->andWhere('e.date <= :end')
            ->setParameter('user', $user)
            ->setParameter('start', $fromDate)
            ->setParameter('end', $toDate)
            ->getQuery()
            ->getResult();
        $manualEntries = $this->entityManager->getRepository(PerformanceManualEntry::class)->createQueryBuilder('m')
            ->where('m.user = :user')
            ->andWhere('m.date >= :start')
            ->andWhere('m.date <= :end')
            ->setParameter('user', $user)
            ->setParameter('start', $fromDate)
            ->setParameter('end', $toDate)
            ->getQuery()
            ->getResult();

        return $this->ledgerAdjuster->apply($baseLedger, $fromStr, $exclusions, $manualEntries);
    }

    /**
     * @param array<string, array> $ledger
     * @return array<string, array>
     */
    private function _filterLedger(array $ledger, string $fromStr, ?string $toStr): array
    {
        $filtered = [];
        foreach ($ledger as $dateStr => $dayData) {
            if ($dateStr < $fromStr || ($toStr !== null && $dateStr > $toStr)) {
                continue;
            }
            $filtered[$dateStr] = $dayData;
        }

        return $filtered;
    }

    private function _today(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable())->setTime(0, 0);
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
