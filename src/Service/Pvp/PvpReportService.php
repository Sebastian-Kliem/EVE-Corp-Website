<?php

namespace App\Service\Pvp;

use App\Entity\EveCharacter;
use App\Entity\EveKillmail;
use App\Service\Eve\EveNameResolver;
use App\Service\SdeService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Builds kill/loss overviews for any set of characters (one user today, a whole corp later).
 * A killmail involving several of the given characters is counted once.
 */
class PvpReportService
{
    private const ZKILLBOARD_URL = 'https://zkillboard.com/kill/%s/';

    /** @var array<int, array{name: string, security: ?float, region: ?string}> */
    private array $systemCache = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SdeService $sdeService,
        private readonly EveNameResolver $nameResolver
    ) {}

    /**
     * @param EveCharacter[] $characters
     * @return array{killmails: list<array<string, mixed>>, availableYears: list<int>}
     */
    public function buildOverview(array $characters, ?int $year): array
    {
        if (empty($characters)) {
            return ['killmails' => [], 'availableYears' => []];
        }

        $groupedKillmails = $this->_groupByKillmailId($this->_loadKillmails($characters, $year));

        $typeIds = [];
        $entityIds = [];
        foreach ($groupedKillmails as $entries) {
            $data = $entries[0]->getData();
            $typeIds[] = (int)($data['victim']['ship_type_id'] ?? 0);
            $entityIds = array_merge($entityIds, $this->_collectVictimIds($data));
            $finalBlow = $this->_findFinalBlow($data['attackers'] ?? []);
            if ($finalBlow !== null) {
                $typeIds[] = (int)($finalBlow['ship_type_id'] ?? 0);
                $entityIds = array_merge($entityIds, $this->_collectParticipantIds($finalBlow));
            }
        }

        $typeNames = $this->_resolveTypeNames($typeIds);
        $names = $this->nameResolver->resolve($entityIds);

        $rows = [];
        foreach ($groupedKillmails as $entries) {
            $rows[] = $this->_buildRow($entries, $typeNames, $names);
        }

        return [
            'killmails' => $rows,
            'availableYears' => $this->_findAvailableYears($characters),
        ];
    }

    /**
     * @param EveCharacter[] $characters
     * @return array<string, mixed>|null null if none of the characters is involved in the killmail
     */
    public function buildDetail(array $characters, string $killmailId): ?array
    {
        if (empty($characters)) {
            return null;
        }

        /** @var EveKillmail[] $entries */
        $entries = $this->entityManager->getRepository(EveKillmail::class)->findBy([
            'character' => $characters,
            'killmailId' => $killmailId,
        ]);
        if (empty($entries)) {
            return null;
        }

        $data = $entries[0]->getData();
        $attackers = $data['attackers'] ?? [];
        $victimItems = $data['victim']['items'] ?? [];

        $typeIds = [(int)($data['victim']['ship_type_id'] ?? 0)];
        $entityIds = $this->_collectVictimIds($data);
        foreach ($attackers as $attacker) {
            $typeIds[] = (int)($attacker['ship_type_id'] ?? 0);
            $typeIds[] = (int)($attacker['weapon_type_id'] ?? 0);
            $entityIds = array_merge($entityIds, $this->_collectParticipantIds($attacker));
        }
        foreach ($this->_flattenItems($victimItems) as $item) {
            $typeIds[] = (int)$item['item_type_id'];
        }

        $typeNames = $this->_resolveTypeNames($typeIds);
        $names = $this->nameResolver->resolve($entityIds);
        $ownCharacterIds = $this->_collectOwnCharacterIds($characters);

        $row = $this->_buildRow($entries, $typeNames, $names);
        $row['items'] = $this->_buildItems($victimItems, $this->_findStoredPrices($entries), $typeNames);
        $row['attackers'] = $this->_buildAttackers($attackers, $typeNames, $names, $ownCharacterIds);
        $row['damageTaken'] = (int)($data['victim']['damage_taken'] ?? 0);

        return $row;
    }

    /**
     * @param EveCharacter[] $characters
     * @return EveKillmail[]
     */
    private function _loadKillmails(array $characters, ?int $year): array
    {
        $queryBuilder = $this->entityManager->getRepository(EveKillmail::class)->createQueryBuilder('k')
            ->where('k.character IN (:characters)')
            ->setParameter('characters', $characters)
            ->orderBy('k.killmailTime', 'DESC');

        if ($year !== null) {
            $queryBuilder
                ->andWhere('k.killmailTime >= :start')
                ->andWhere('k.killmailTime < :end')
                ->setParameter('start', new \DateTimeImmutable(sprintf('%d-01-01 00:00:00', $year)))
                ->setParameter('end', new \DateTimeImmutable(sprintf('%d-01-01 00:00:00', $year + 1)));
        }

        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * @param EveKillmail[] $killmails
     * @return array<string, EveKillmail[]> keeps the time order of the input
     */
    private function _groupByKillmailId(array $killmails): array
    {
        $grouped = [];
        foreach ($killmails as $killmail) {
            $grouped[(string)$killmail->getKillmailId()][] = $killmail;
        }

        return $grouped;
    }

    /**
     * @param EveCharacter[] $characters
     * @return list<int>
     */
    private function _findAvailableYears(array $characters): array
    {
        $range = $this->entityManager->getRepository(EveKillmail::class)->createQueryBuilder('k')
            ->select('MIN(k.killmailTime) AS firstTime, MAX(k.killmailTime) AS lastTime')
            ->where('k.character IN (:characters)')
            ->setParameter('characters', $characters)
            ->getQuery()
            ->getSingleResult();

        if (empty($range['firstTime']) || empty($range['lastTime'])) {
            return [];
        }

        $years = [];
        $lastYear = (int)(new \DateTimeImmutable($range['lastTime']))->format('Y');
        for ($year = (int)(new \DateTimeImmutable($range['firstTime']))->format('Y'); $year <= $lastYear; $year++) {
            $years[] = $year;
        }

        return array_reverse($years);
    }

    /**
     * @param EveKillmail[] $entries all stored copies of one killmail
     * @param array<int, string> $typeNames
     * @param array<int, string> $names
     * @return array<string, mixed>
     */
    private function _buildRow(array $entries, array $typeNames, array $names): array
    {
        $first = $entries[0];
        $data = $first->getData();
        $victim = $data['victim'] ?? [];
        $shipTypeId = (int)($victim['ship_type_id'] ?? 0);
        $finalBlow = $this->_findFinalBlow($data['attackers'] ?? []);

        $isLoss = false;
        $ownCharacters = [];
        foreach ($entries as $entry) {
            if ($entry->isLoss()) {
                $isLoss = true;
            }
            $ownCharacters[] = (string)$entry->getCharacter()?->getName();
        }

        return [
            'killmailId' => (string)$first->getKillmailId(),
            'time' => $first->getKillmailTime()?->format(\DateTimeInterface::ATOM),
            'type' => $isLoss ? 'loss' : 'kill',
            'value' => $this->_findValue($entries),
            'solarSystem' => $this->_resolveSystem((int)$first->getSolarSystemId()),
            'ship' => ['typeId' => $shipTypeId, 'name' => $typeNames[$shipTypeId] ?? ('Ship #' . $shipTypeId)],
            'victim' => $this->_buildParticipant($victim, $names),
            'finalBlow' => $finalBlow !== null ? $this->_buildParticipant($finalBlow, $names) + [
                'shipName' => $typeNames[(int)($finalBlow['ship_type_id'] ?? 0)] ?? null,
            ] : null,
            'attackerCount' => count($data['attackers'] ?? []),
            'ownCharacters' => array_values(array_unique($ownCharacters)),
            'zkillboardUrl' => sprintf(self::ZKILLBOARD_URL, $first->getKillmailId()),
        ];
    }

    /**
     * @param EveKillmail[] $entries
     */
    private function _findValue(array $entries): ?float
    {
        foreach ($entries as $entry) {
            if ($entry->getTotalValue() !== null) {
                return $entry->getTotalValue();
            }
        }

        return null;
    }

    /**
     * @param EveKillmail[] $entries
     * @return array<int, float>
     */
    private function _findStoredPrices(array $entries): array
    {
        foreach ($entries as $entry) {
            if ($entry->getItemPrices() !== null) {
                $prices = [];
                foreach ($entry->getItemPrices() as $typeId => $price) {
                    $prices[(int)$typeId] = (float)$price;
                }
                return $prices;
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $participant victim or attacker block of the ESI killmail
     * @param array<int, string> $names
     * @return array<string, mixed>
     */
    private function _buildParticipant(array $participant, array $names): array
    {
        $characterId = isset($participant['character_id']) ? (int)$participant['character_id'] : null;
        $corporationId = isset($participant['corporation_id']) ? (int)$participant['corporation_id'] : null;
        $allianceId = isset($participant['alliance_id']) ? (int)$participant['alliance_id'] : null;
        $factionId = isset($participant['faction_id']) ? (int)$participant['faction_id'] : null;

        return [
            'characterId' => $characterId,
            'characterName' => $characterId !== null ? ($names[$characterId] ?? null) : null,
            'corporationId' => $corporationId,
            'corporationName' => $corporationId !== null ? ($names[$corporationId] ?? null) : null,
            'allianceId' => $allianceId,
            'allianceName' => $allianceId !== null ? ($names[$allianceId] ?? null) : null,
            'factionName' => $factionId !== null ? ($names[$factionId] ?? null) : null,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $attackers
     * @param array<int, string> $typeNames
     * @param array<int, string> $names
     * @param array<int, true> $ownCharacterIds
     * @return list<array<string, mixed>>
     */
    private function _buildAttackers(array $attackers, array $typeNames, array $names, array $ownCharacterIds): array
    {
        $rows = [];
        foreach ($attackers as $attacker) {
            $shipTypeId = (int)($attacker['ship_type_id'] ?? 0);
            $weaponTypeId = (int)($attacker['weapon_type_id'] ?? 0);
            $characterId = (int)($attacker['character_id'] ?? 0);

            $rows[] = $this->_buildParticipant($attacker, $names) + [
                'shipTypeId' => $shipTypeId ?: null,
                'shipName' => $shipTypeId ? ($typeNames[$shipTypeId] ?? null) : null,
                'weaponName' => $weaponTypeId ? ($typeNames[$weaponTypeId] ?? null) : null,
                'damageDone' => (int)($attacker['damage_done'] ?? 0),
                'finalBlow' => (bool)($attacker['final_blow'] ?? false),
                'isOwn' => isset($ownCharacterIds[$characterId]),
            ];
        }

        usort($rows, fn($left, $right) => $right['damageDone'] <=> $left['damageDone']);

        return $rows;
    }

    /**
     * @param array<int, array<string, mixed>> $victimItems
     * @param array<int, float> $prices
     * @param array<int, string> $typeNames
     * @return list<array<string, mixed>>
     */
    private function _buildItems(array $victimItems, array $prices, array $typeNames): array
    {
        $rows = [];
        foreach ($this->_flattenItems($victimItems) as $item) {
            $typeId = (int)$item['item_type_id'];
            $destroyed = (int)($item['quantity_destroyed'] ?? 0);
            $dropped = (int)($item['quantity_dropped'] ?? 0);
            $isBlueprintCopy = (int)($item['singleton'] ?? 0) === 2;
            $unitPrice = $isBlueprintCopy ? 0.0 : ($prices[$typeId] ?? 0.0);

            $rows[] = [
                'typeId' => $typeId,
                'name' => $typeNames[$typeId] ?? ('Item #' . $typeId),
                'slot' => KillmailSlot::fromFlag((int)($item['flag'] ?? 0)),
                'destroyed' => $destroyed,
                'dropped' => $dropped,
                'unitPrice' => $unitPrice,
                'totalValue' => ($destroyed + $dropped) * $unitPrice,
            ];
        }

        return $rows;
    }

    /**
     * Nested container content inherits the slot of its container.
     *
     * @param array<int, array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function _flattenItems(array $items, ?int $parentFlag = null): array
    {
        $flatItems = [];
        foreach ($items as $item) {
            if (!isset($item['item_type_id'])) {
                continue;
            }
            if ($parentFlag !== null) {
                $item['flag'] = $parentFlag;
            }
            $flatItems[] = $item;

            if (isset($item['items']) && is_array($item['items'])) {
                $nestedItems = $this->_flattenItems($item['items'], (int)($item['flag'] ?? 0));
                foreach ($nestedItems as $nestedItem) {
                    $flatItems[] = $nestedItem;
                }
            }
        }

        return $flatItems;
    }

    /**
     * @param array<int, array<string, mixed>> $attackers
     * @return array<string, mixed>|null
     */
    private function _findFinalBlow(array $attackers): ?array
    {
        foreach ($attackers as $attacker) {
            if (!empty($attacker['final_blow'])) {
                return $attacker;
            }
        }

        return $attackers[0] ?? null;
    }

    /**
     * @param array<string, mixed> $data
     * @return int[]
     */
    private function _collectVictimIds(array $data): array
    {
        return $this->_collectParticipantIds($data['victim'] ?? []);
    }

    /**
     * @param array<string, mixed> $participant
     * @return int[]
     */
    private function _collectParticipantIds(array $participant): array
    {
        $ids = [];
        foreach (['character_id', 'corporation_id', 'alliance_id', 'faction_id'] as $key) {
            if (!empty($participant[$key])) {
                $ids[] = (int)$participant[$key];
            }
        }

        return $ids;
    }

    /**
     * @param EveCharacter[] $characters
     * @return array<int, true>
     */
    private function _collectOwnCharacterIds(array $characters): array
    {
        $ids = [];
        foreach ($characters as $character) {
            $ids[(int)$character->getId()] = true;
        }

        return $ids;
    }

    /**
     * @param int[] $typeIds
     * @return array<int, string>
     */
    private function _resolveTypeNames(array $typeIds): array
    {
        $typeNames = [];
        foreach ($this->sdeService->getItemsDetails(array_filter($typeIds)) as $typeId => $details) {
            $typeNames[(int)$typeId] = (string)$details['name'];
        }

        return $typeNames;
    }

    /**
     * @return array{id: int, name: string, security: ?float, region: ?string}
     */
    private function _resolveSystem(int $solarSystemId): array
    {
        if (!isset($this->systemCache[$solarSystemId])) {
            $info = $this->sdeService->getSolarSystemInfo($solarSystemId);
            $this->systemCache[$solarSystemId] = [
                'name' => $info['solarSystemName'] ?? ('System #' . $solarSystemId),
                'security' => $info['security'] ?? null,
                'region' => $info['regionName'] ?? null,
            ];
        }

        return ['id' => $solarSystemId] + $this->systemCache[$solarSystemId];
    }
}
