<?php

namespace App\Service\Cron;

use App\Entity\EveCharacter;
use App\Service\Esi\EsiMissingScopeException;
use App\Service\Fitting\FittingIngameSync;
use App\Service\Fitting\FittingSharingConsent;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Imports the personal in-game fittings of all consenting users into the fitting library.
 */
class UpdateCharacterFittingsTask implements CronTaskInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FittingIngameSync $ingameSync,
        private readonly FittingSharingConsent $sharingConsent,
        private readonly LoggerInterface $logger
    ) {}

    public function getCommandName(): string
    {
        return 'character:sync-fittings';
    }

    public function execute(): void
    {
        $purged = $this->sharingConsent->purgeAllWithoutConsent();
        if ($purged['copies'] > 0 || $purged['fittings'] > 0) {
            $this->logger->info(sprintf('[Cron] Removed %d in-game copies and %d fittings of users without sharing consent.', $purged['copies'], $purged['fittings']));
        }

        /** @var EveCharacter[] $characters */
        $characters = $this->entityManager->getRepository(EveCharacter::class)->findSyncableCharacters();
        $this->logger->info(sprintf('[Cron] Starting sync-fittings for %d characters.', count($characters)));

        foreach ($characters as $character) {
            if (!$this->sharingConsent->isGranted($character->getUser()) || !$this->ingameSync->canRead($character)) {
                continue;
            }

            try {
                $result = $this->ingameSync->importForCharacter($character);
                $this->logger->debug(sprintf('[Cron] Fittings of %s: %d in game, %d new, %d removed.', $character->getName(), $result['total'], $result['created'], $result['removed']));
            } catch (EsiMissingScopeException $e) {
                continue;
            } catch (\Exception $e) {
                $this->logger->error(sprintf('[Cron] Failed to sync fittings for character %s (%d): %s', $character->getName(), $character->getId(), $e->getMessage()));
            }
        }

        $this->logger->info('[Cron] Finished sync-fittings execution.');
    }
}
