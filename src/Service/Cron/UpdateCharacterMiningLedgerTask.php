<?php

namespace App\Service\Cron;

use App\Entity\EveCharacter;
use App\Entity\EveCharacterMiningRecord;
use App\Service\Esi\EsiClient;
use App\Service\PerformanceLedgerStore;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

class UpdateCharacterMiningLedgerTask implements CronTaskInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly EsiClient $esiClient,
        private readonly PerformanceLedgerStore $performanceLedgerStore,
        private readonly LoggerInterface $logger
    ) {}

    public function getCommandName(): string
    {
        return 'character:sync-mining-ledger';
    }

    public function execute(): void
    {
        $characterRepository = $this->entityManager->getRepository(EveCharacter::class);
        /** @var EveCharacter[] $characters */
        $characters = $characterRepository->findSyncableCharacters();

        $this->logger->info(sprintf('[Cron] Starting sync-mining-ledger for %d characters.', count($characters)));

        $syncedUserIds = [];
        foreach ($characters as $character) {
            if (empty($character->getRefreshToken())) {
                continue;
            }

            try {
                $recordsUpdated = $this->_syncMiningLedger($character);
                $userId = $character->getUser()?->getId();
                if ($recordsUpdated && $userId !== null) {
                    $syncedUserIds[$userId] = true;
                }
            } catch (\Exception $e) {
                $this->logger->error(sprintf(
                    '[Cron] Failed to sync mining ledger for character %s (%d): %s',
                    $character->getName(),
                    $character->getId(),
                    $e->getMessage()
                ));
            }
        }

        $this->performanceLedgerStore->refreshUsers(array_keys($syncedUserIds));
        $this->logger->info('[Cron] Finished sync-mining-ledger execution.');
    }

    /**
     * @return bool true if fresh mining records were stored, false while the ESI response is still cached
     */
    private function _syncMiningLedger(EveCharacter $character): bool
    {
        $this->logger->debug(sprintf('[Cron] Syncing mining ledger for character %s...', $character->getName()));

        try {
            $response = $this->esiClient->requestAllPages(
                sprintf('characters/%d/mining/', $character->getId()),
                [],
                $character
            );

            if ($response['fromCache']) {
                $this->logger->info(sprintf('[Cron] Mining ledger for character %s is still cached. Skipping update.', $character->getName()));
                return false;
            }

            $allRecords = $response['data'];
        } catch (\Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface $e) {
            if ($e->getResponse()->getStatusCode() === 404) {
                $allRecords = [];
            } else {
                throw $e;
            }
        }

        if (empty($allRecords)) {
            $character->setLastMiningUpdate(new \DateTimeImmutable());
            $this->entityManager->flush();
            $this->logger->info(sprintf('[Cron] No mining records found for character %s.', $character->getName()));
            return false;
        }

        // Find oldest date in the ESI response
        $oldestDateStr = null;
        foreach ($allRecords as $record) {
            $dateStr = $record['date'];
            if ($oldestDateStr === null || strcmp($dateStr, $oldestDateStr) < 0) {
                $oldestDateStr = $dateStr;
            }
        }

        $oldestDate = new \DateTimeImmutable($oldestDateStr);

        $this->entityManager->wrapInTransaction(function() use ($character, $allRecords, $oldestDate) {
            // 1. Delete records since oldestDate to overwrite them without duplicates
            $this->entityManager->createQueryBuilder()
                ->delete(EveCharacterMiningRecord::class, 'r')
                ->where('r.character = :char')
                ->andWhere('r.date >= :oldestDate')
                ->setParameter('char', $character)
                ->setParameter('oldestDate', $oldestDate->format('Y-m-d'))
                ->getQuery()
                ->execute();

            // 2. Insert new records in batches
            $batchSize = 250;
            $i = 0;

            foreach ($allRecords as $recordData) {
                $record = new EveCharacterMiningRecord();
                $record->setCharacter($character);
                $record->setDate(new \DateTimeImmutable($recordData['date']));
                $record->setSolarSystemId((int)$recordData['solar_system_id']);
                $record->setTypeId((int)$recordData['type_id']);
                $record->setQuantity((string)$recordData['quantity']);

                $this->entityManager->persist($record);
                $i++;

                if (($i % $batchSize) === 0) {
                    $this->entityManager->flush();
                }
            }

            $character->setLastMiningUpdate(new \DateTimeImmutable());
            $this->entityManager->flush();
        });

        $this->logger->info(sprintf(
            '[Cron] Successfully updated %d mining records (since %s) for character %s.',
            count($allRecords),
            $oldestDateStr,
            $character->getName()
        ));

        return true;
    }
}
