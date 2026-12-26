<?php

namespace App\Service\Pi;

use App\Entity\EveCharacter;
use App\Entity\EveCharacterPi;
use App\Entity\User;
use App\Service\PiStockService;
use App\Service\SdeService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Hauling plan between the planets of all characters of a user, based on the synced PI layouts.
 */
class PiLogisticsService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SdeService $sdeService,
        private readonly PiStockService $piStockService,
        private readonly PiLogisticsCalculator $calculator
    ) {}

    /**
     * @return array{materials: list<array<string, mixed>>, destinations: list<array<string, mixed>>, oldestSync: ?string}
     */
    public function getLogistics(User $user): array
    {
        $characters = [];
        $oldestSync = null;
        foreach ($this->entityManager->getRepository(EveCharacter::class)->findBy(['user' => $user]) as $character) {
            $piEntry = $this->entityManager->getRepository(EveCharacterPi::class)->findOneBy(['character' => $character]);
            if ($piEntry === null) {
                continue;
            }
            $characters[] = [
                'characterId' => (int)$character->getId(),
                'characterName' => (string)$character->getName(),
                'planets' => $piEntry->getPiData()['planets'] ?? [],
            ];
            $lastUpdated = $piEntry->getLastUpdated();
            if ($oldestSync === null || $lastUpdated < $oldestSync) {
                $oldestSync = $lastUpdated;
            }
        }

        $result = $this->calculator->calculate($characters, $this->_loadCommodities(), $this->_loadStock($user), true);
        $result['oldestSync'] = $oldestSync?->format(\DateTimeInterface::ATOM);

        return $result;
    }

    /**
     * @return array<int, array{name: string, tier: int, volume: float}>
     */
    private function _loadCommodities(): array
    {
        $commoditiesByTypeId = [];
        foreach ($this->sdeService->getPlanetaryCommodities() as $commodity) {
            $commoditiesByTypeId[$commodity['typeId']] = ['name' => $commodity['name'], 'tier' => $commodity['tier'], 'volume' => $commodity['volume']];
        }

        return $commoditiesByTypeId;
    }

    /**
     * @return array<int, int>
     */
    private function _loadStock(User $user): array
    {
        $stockByTypeId = [];
        foreach ($this->piStockService->getStockOverview($user)['tiers'] as $tier) {
            foreach ($tier['items'] as $item) {
                $stockByTypeId[$item['typeId']] = $item['total'];
            }
        }

        return $stockByTypeId;
    }
}
