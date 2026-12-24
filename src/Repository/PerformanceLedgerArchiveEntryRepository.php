<?php

namespace App\Repository;

use App\Entity\PerformanceLedgerArchiveEntry;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PerformanceLedgerArchiveEntry>
 */
class PerformanceLedgerArchiveEntryRepository extends ServiceEntityRepository
{
    private const INSERT_BATCH_SIZE = 500;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PerformanceLedgerArchiveEntry::class);
    }

    /**
     * Stores the detail rows of the given ledger days.
     *
     * @param array<string, array{details: array<int, array<string, mixed>>}> $ledgerDays [Y-m-d] => day data
     */
    public function insertLedgerDays(User $user, array $ledgerDays): void
    {
        $rows = [];
        foreach ($ledgerDays as $dateStr => $dayData) {
            foreach ($dayData['details'] as $detail) {
                $rows[] = [
                    (int)$user->getId(),
                    (string)$dateStr,
                    mb_substr((string)$detail['character'], 0, 255),
                    mb_substr((string)$detail['category'], 0, 32),
                    (int)($detail['typeId'] ?? 0),
                    mb_substr((string)$detail['typeName'], 0, 255),
                    (float)$detail['quantity'],
                    (float)$detail['price'],
                    (float)$detail['totalValue'],
                    !empty($detail['isWallet']) ? 1 : 0,
                ];
            }
        }

        $connection = $this->getEntityManager()->getConnection();
        foreach (array_chunk($rows, self::INSERT_BATCH_SIZE) as $batch) {
            $placeholders = [];
            $parameters = [];
            foreach ($batch as $row) {
                $placeholders[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
                foreach ($row as $value) {
                    $parameters[] = $value;
                }
            }
            $connection->executeStatement(
                'INSERT INTO performance_ledger_archive_entry (user_id, date, character_name, category, type_id, type_name, quantity, price, total_value, is_wallet) VALUES ' . implode(', ', $placeholders),
                $parameters
            );
        }
    }

    public function deleteFrom(User $user, \DateTimeImmutable $fromDate): int
    {
        return (int)$this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM performance_ledger_archive_entry WHERE user_id = ? AND date >= ?',
            [(int)$user->getId(), $fromDate->format('Y-m-d')]
        );
    }

    /**
     * Loads archived days in the ledger format of PerformanceEngine::calculateBaseLedger().
     *
     * @return array<string, array{date: string, summary: array, details: list<array<string, mixed>>}>
     */
    public function loadLedger(User $user, \DateTimeImmutable $fromDate, \DateTimeImmutable $toDate): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT date, character_name, category, type_id, type_name, quantity, price, total_value, is_wallet
             FROM performance_ledger_archive_entry
             WHERE user_id = ? AND date >= ? AND date <= ?',
            [(int)$user->getId(), $fromDate->format('Y-m-d'), $toDate->format('Y-m-d')]
        );

        $ledger = [];
        foreach ($rows as $row) {
            $dateStr = (string)$row['date'];
            if (!isset($ledger[$dateStr])) {
                $ledger[$dateStr] = ['date' => $dateStr, 'summary' => [], 'details' => []];
            }
            $ledger[$dateStr]['details'][] = [
                'character' => (string)$row['character_name'],
                'category' => (string)$row['category'],
                'typeName' => (string)$row['type_name'],
                'quantity' => (float)$row['quantity'],
                'price' => (float)$row['price'],
                'totalValue' => (float)$row['total_value'],
                'isWallet' => (bool)$row['is_wallet'],
                'typeId' => (int)$row['type_id'],
            ];
        }

        return $ledger;
    }
}
