<?php

namespace App\Service;

use App\Entity\EveCharacter;
use App\Entity\EveCharacterAsset;
use App\Entity\EveCorporationAsset;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Stored planetary commodities of a user grouped by tier (P0 to P4).
 * Items still waiting in customs offices are ignored, they are not picked up yet.
 */
class PiStockService
{
    private const CUSTOMS_OFFICE_TYPE_IDS = [2233, 4318];
    private const CUSTOMS_OFFICE_NAME_PATTERN = '/custom|zollamt|poco/i';
    // Fallback name of LocationService when ESI cannot resolve a player location (customs offices never resolve)
    private const UNRESOLVED_STRUCTURE_NAME = 'Spieler-Struktur';
    private const PLAYER_LOCATION_MIN_ID = 1000000000000;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly OwnedStockService $ownedStockService,
        private readonly LocationService $locationService,
        private readonly SdeService $sdeService
    ) {}

    /**
     * @return array{tiers: list<array{tier: int, total: int, items: list<array<string, mixed>>}>, targets: array<int, array{min: int, max: int}>}
     */
    public function getStockOverview(User $user): array
    {
        $commodities = $this->sdeService->getPlanetaryCommodities();
        $piTypeIds = [];
        foreach ($commodities as $commodity) {
            $piTypeIds[$commodity['typeId']] = true;
        }

        $ownedStock = $this->ownedStockService->getOwnedStock($user, array_keys($piTypeIds), false, false, true);
        $customsOfficeIds = $this->_findCustomsOfficeIds($user, $ownedStock, $piTypeIds);

        $tiers = [];
        foreach (User::PI_TIERS as $tier) {
            $tiers[$tier] = ['tier' => $tier, 'total' => 0, 'items' => []];
        }

        foreach ($commodities as $commodity) {
            $item = $this->_buildItem($commodity, $ownedStock[$commodity['typeId']]['locations'] ?? [], $customsOfficeIds);
            $tiers[$commodity['tier']]['items'][] = $item;
            $tiers[$commodity['tier']]['total'] += $item['total'];
        }

        return [
            'tiers' => array_values($tiers),
            'targets' => $user->getPiStockTargets(),
        ];
    }

    /**
     * @param array{typeId: int, name: string, tier: int} $commodity
     * @param list<array{locationId: int, location: string, system: ?string, path: string, owner: string, quantity: int}> $locations
     * @param array<int, true> $customsOfficeIds
     * @return array{typeId: int, name: string, tier: int, total: int, locations: list<array<string, mixed>>}
     */
    private function _buildItem(array $commodity, array $locations, array $customsOfficeIds): array
    {
        $storedLocations = [];
        $total = 0;
        foreach ($locations as $location) {
            if (isset($customsOfficeIds[$location['locationId']])) {
                continue;
            }
            unset($location['locationId']);
            $storedLocations[] = $location;
            $total += $location['quantity'];
        }

        return [
            'typeId' => $commodity['typeId'],
            'name' => $commodity['name'],
            'tier' => $commodity['tier'],
            'total' => $total,
            'locations' => $storedLocations,
        ];
    }

    /**
     * Root locations of the stock that are customs offices.
     *
     * @param array<int, array{total: int, locations: list<array{locationId: int, location: string, system: ?string, path: string, owner: string, quantity: int}>}> $ownedStock
     * @param array<int, true> $piTypeIds
     * @return array<int, true>
     */
    private function _findCustomsOfficeIds(User $user, array $ownedStock, array $piTypeIds): array
    {
        $candidateIds = [];
        foreach ($ownedStock as $stock) {
            foreach ($stock['locations'] as $location) {
                // Customs offices hold no containers, so the item lies directly in the location
                if ($location['locationId'] >= self::PLAYER_LOCATION_MIN_ID && $location['path'] === '') {
                    $candidateIds[$location['locationId']] = true;
                }
            }
        }

        $customsOfficeIds = [];
        foreach (array_keys($candidateIds) as $locationId) {
            if ($this->_isCustomsOffice($user, $locationId, $piTypeIds)) {
                $customsOfficeIds[$locationId] = true;
            }
        }

        return $customsOfficeIds;
    }

    /**
     * @param array<int, true> $piTypeIds
     */
    private function _isCustomsOffice(User $user, int $locationId, array $piTypeIds): bool
    {
        $corpAsset = $this->entityManager->getRepository(EveCorporationAsset::class)->findOneBy(['itemId' => $locationId]);
        if ($corpAsset !== null && in_array($corpAsset->getTypeId(), self::CUSTOMS_OFFICE_TYPE_IDS, true)) {
            return true;
        }

        // Already resolved by OwnedStockService, served from the request cache
        $rawName = (string)($this->locationService->resolveLocation($locationId)['rawName'] ?? '');
        if (preg_match(self::CUSTOMS_OFFICE_NAME_PATTERN, $rawName)) {
            return true;
        }

        return $rawName === self::UNRESOLVED_STRUCTURE_NAME && $this->_holdsOnlyPlanetaryCommodities($user, $locationId, $piTypeIds);
    }

    /**
     * @param array<int, true> $piTypeIds
     */
    private function _holdsOnlyPlanetaryCommodities(User $user, int $locationId, array $piTypeIds): bool
    {
        $characters = $this->entityManager->getRepository(EveCharacter::class)->findBy(['user' => $user]);
        $typeIds = $this->entityManager->getRepository(EveCharacterAsset::class)->createQueryBuilder('a')
            ->select('DISTINCT a.typeId')
            ->where('a.character IN (:characters)')
            ->andWhere('a.locationId = :locationId')
            ->setParameter('characters', $characters)
            ->setParameter('locationId', $locationId)
            ->getQuery()
            ->getSingleColumnResult();

        foreach ($typeIds as $typeId) {
            if (!isset($piTypeIds[(int)$typeId])) {
                return false;
            }
        }

        return $typeIds !== [];
    }
}
