<?php

namespace App\Service\Pi;

/**
 * Derives the hauling plan between planets from synced PI layouts:
 * what each planet produces beyond its own use (export) and what its factories need from outside (import).
 * Raw resources (P0) are extracted and processed on the same planet and are not part of the plan.
 */
class PiLogisticsCalculator
{
    private const SECONDS_PER_HOUR = 3600;
    // Rates below this are rounding noise of the per-hour conversion
    private const MIN_RATE_PER_HOUR = 0.01;

    /**
     * @param list<array{characterId: int, characterName: string, planets: list<array<string, mixed>>}> $characters
     * @param array<int, array{name: string, tier: int, volume?: float}> $commoditiesByTypeId
     * @param array<int, int> $stockByTypeId stored quantity per type
     * @return array{materials: list<array<string, mixed>>, destinations: list<array<string, mixed>>, flow: array{nodes: list<array<string, mixed>>, edges: list<array{fromTypeId: int, toTypeId: int, perHour: float}>}}
     */
    public function calculate(array $characters, array $commoditiesByTypeId, array $stockByTypeId): array
    {
        $planetFlows = [];
        foreach ($characters as $character) {
            foreach ($character['planets'] as $planet) {
                $planetFlows[] = $this->_buildPlanetFlow($character, $planet, $commoditiesByTypeId);
            }
        }

        return [
            'materials' => $this->_buildMaterials($planetFlows, $commoditiesByTypeId, $stockByTypeId),
            'destinations' => $this->_buildDestinations($planetFlows, $commoditiesByTypeId, $stockByTypeId),
            'flow' => $this->_buildFlow($planetFlows, $commoditiesByTypeId, $stockByTypeId),
        ];
    }

    /**
     * Net rate per material of one planet plus the launchpads its imports are fed into.
     *
     * @param array{characterId: int, characterName: string} $character
     * @param array<string, mixed> $planet
     * @param array<int, array{name: string, tier: int, volume?: float}> $commoditiesByTypeId
     * @return array<string, mixed>
     */
    private function _buildPlanetFlow(array $character, array $planet, array $commoditiesByTypeId): array
    {
        $netRates = [];
        $factoryCounts = [];
        $producedRates = [];
        $consumedRates = [];
        $edgeRates = [];
        foreach ($planet['pins'] ?? [] as $pin) {
            $factoryInfo = $pin['factory_info'] ?? null;
            if (!is_array($factoryInfo) || (int)($factoryInfo['cycle_time'] ?? 0) <= 0) {
                continue;
            }
            $cyclesPerHour = self::SECONDS_PER_HOUR / (int)$factoryInfo['cycle_time'];
            $outputTypeIds = [];
            foreach ($factoryInfo['outputs'] ?? [] as $output) {
                $typeId = (int)$output['type_id'];
                $rate = (int)$output['quantity'] * $cyclesPerHour;
                $netRates[$typeId] = ($netRates[$typeId] ?? 0) + $rate;
                $producedRates[$typeId] = ($producedRates[$typeId] ?? 0) + $rate;
                $factoryCounts[$typeId] = ($factoryCounts[$typeId] ?? 0) + 1;
                $outputTypeIds[] = $typeId;
            }
            foreach ($factoryInfo['inputs'] ?? [] as $input) {
                $typeId = (int)$input['type_id'];
                $rate = (int)$input['quantity'] * $cyclesPerHour;
                $netRates[$typeId] = ($netRates[$typeId] ?? 0) - $rate;
                $consumedRates[$typeId] = ($consumedRates[$typeId] ?? 0) + $rate;
                foreach ($outputTypeIds as $outputTypeId) {
                    $edgeRates[$typeId][$outputTypeId] = ($edgeRates[$typeId][$outputTypeId] ?? 0) + $rate;
                }
            }
        }

        $imports = [];
        $exports = [];
        foreach ($netRates as $typeId => $rate) {
            if (($commoditiesByTypeId[$typeId]['tier'] ?? 0) === 0) {
                continue;
            }
            if ($rate > self::MIN_RATE_PER_HOUR) {
                $exports[$typeId] = $rate;
            } elseif ($rate < -self::MIN_RATE_PER_HOUR) {
                $imports[$typeId] = -$rate;
            }
        }

        return [
            'characterId' => $character['characterId'],
            'characterName' => $character['characterName'],
            'planetId' => (int)($planet['planet_id'] ?? 0),
            'planetName' => (string)($planet['name'] ?? ''),
            'planetType' => (string)($planet['type'] ?? ''),
            'imports' => $imports,
            'exports' => $exports,
            'factoryCounts' => $factoryCounts,
            'producedRates' => $producedRates,
            'consumedRates' => $consumedRates,
            'edgeRates' => $edgeRates,
            'launchpadsByTypeId' => $this->_mapImportLaunchpads($planet),
        ];
    }

    /**
     * Launchpads and storages that feed factories, keyed by the material they hand out.
     *
     * @param array<string, mixed> $planet
     * @return array<int, list<array{pinId: string, label: string}>>
     */
    private function _mapImportLaunchpads(array $planet): array
    {
        $launchpadsByTypeId = [];
        foreach ($planet['pins'] ?? [] as $pin) {
            $category = $pin['category'] ?? '';
            if ($category !== 'launchpad' && $category !== 'storage') {
                continue;
            }
            $pinId = (string)$pin['pin_id'];
            $label = sprintf('%s %s', $category === 'launchpad' ? 'Launchpad' : 'Lager', PiPinDesignator::fromPinId($pinId));
            foreach ($pin['supplied_inputs'] ?? [] as $suppliedInput) {
                $launchpadsByTypeId[(int)$suppliedInput['material_id']][$pinId] = ['pinId' => $pinId, 'label' => $label];
            }
        }

        $result = [];
        foreach ($launchpadsByTypeId as $typeId => $launchpads) {
            ksort($launchpads);
            $result[$typeId] = array_values($launchpads);
        }

        return $result;
    }

    /**
     * @param list<array<string, mixed>> $planetFlows
     * @param array<int, array{name: string, tier: int, volume?: float}> $commoditiesByTypeId
     * @param array<int, int> $stockByTypeId
     * @return list<array<string, mixed>>
     */
    private function _buildMaterials(array $planetFlows, array $commoditiesByTypeId, array $stockByTypeId): array
    {
        $materials = [];
        foreach ($planetFlows as $flow) {
            foreach ($flow['exports'] as $typeId => $rate) {
                $this->_initMaterial($materials, $typeId, $commoditiesByTypeId, $stockByTypeId);
                $materials[$typeId]['producedPerHour'] += $rate;
                $materials[$typeId]['producers'][] = $this->_planetReference($flow) + ['perHour' => $rate, 'factories' => $flow['factoryCounts'][$typeId] ?? 0];
            }
            foreach ($flow['imports'] as $typeId => $rate) {
                $this->_initMaterial($materials, $typeId, $commoditiesByTypeId, $stockByTypeId);
                $materials[$typeId]['consumedPerHour'] += $rate;
                $materials[$typeId]['consumers'][] = $this->_planetReference($flow) + ['perHour' => $rate, 'launchpads' => $flow['launchpadsByTypeId'][$typeId] ?? []];
            }
        }

        foreach ($materials as $typeId => $material) {
            $materials[$typeId]['balancePerHour'] = $material['producedPerHour'] - $material['consumedPerHour'];
            $materials[$typeId]['producers'] = $this->_sortByRate($material['producers']);
            $materials[$typeId]['consumers'] = $this->_sortByRate($material['consumers']);
        }

        $materials = array_values($materials);
        usort($materials, fn(array $first, array $second) => [$first['tier'], $first['name']] <=> [$second['tier'], $second['name']]);

        return $materials;
    }

    /**
     * Planets that need materials from elsewhere, each with its deliveries and what it ships out.
     *
     * @param list<array<string, mixed>> $planetFlows
     * @param array<int, array{name: string, tier: int, volume?: float}> $commoditiesByTypeId
     * @param array<int, int> $stockByTypeId
     * @return list<array<string, mixed>>
     */
    private function _buildDestinations(array $planetFlows, array $commoditiesByTypeId, array $stockByTypeId): array
    {
        $destinations = [];
        foreach ($planetFlows as $flow) {
            if ($flow['imports'] === []) {
                continue;
            }

            $deliveries = [];
            foreach ($flow['imports'] as $typeId => $rate) {
                $deliveries[] = [
                    'typeId' => $typeId,
                    'name' => $commoditiesByTypeId[$typeId]['name'] ?? (string)$typeId,
                    'tier' => $commoditiesByTypeId[$typeId]['tier'] ?? 0,
                    'perHour' => $rate,
                    'volume' => $commoditiesByTypeId[$typeId]['volume'] ?? 0.0,
                    'stock' => $stockByTypeId[$typeId] ?? 0,
                    'launchpads' => $flow['launchpadsByTypeId'][$typeId] ?? [],
                ];
            }
            usort($deliveries, fn(array $first, array $second) => $this->_launchpadSortKey($first) <=> $this->_launchpadSortKey($second));

            $products = [];
            foreach ($flow['exports'] as $typeId => $rate) {
                $products[] = [
                    'typeId' => $typeId,
                    'name' => $commoditiesByTypeId[$typeId]['name'] ?? (string)$typeId,
                    'tier' => $commoditiesByTypeId[$typeId]['tier'] ?? 0,
                    'perHour' => $rate,
                ];
            }

            $destinations[] = $this->_planetReference($flow) + ['deliveries' => $deliveries, 'products' => $products];
        }

        usort($destinations, fn(array $first, array $second) => [$first['characterName'], $first['planetName']] <=> [$second['characterName'], $second['planetName']]);

        return $destinations;
    }

    /**
     * Total production and consumption per material including what is processed on the same planet,
     * with edges from each input to the products it is used for. P0 is left out.
     *
     * @param list<array<string, mixed>> $planetFlows
     * @param array<int, array{name: string, tier: int, volume?: float}> $commoditiesByTypeId
     * @param array<int, int> $stockByTypeId
     * @return array{nodes: list<array<string, mixed>>, edges: list<array{fromTypeId: int, toTypeId: int, perHour: float}>}
     */
    private function _buildFlow(array $planetFlows, array $commoditiesByTypeId, array $stockByTypeId): array
    {
        $nodes = [];
        $edges = [];
        foreach ($planetFlows as $flow) {
            foreach ($flow['producedRates'] as $typeId => $rate) {
                if (!$this->_isHauledTier($typeId, $commoditiesByTypeId)) {
                    continue;
                }
                $this->_initFlowNode($nodes, $typeId, $commoditiesByTypeId, $stockByTypeId);
                $nodes[$typeId]['producedPerHour'] += $rate;
                $nodes[$typeId]['planets']++;
                $nodes[$typeId]['factories'] += $flow['factoryCounts'][$typeId] ?? 0;
            }
            foreach ($flow['consumedRates'] as $typeId => $rate) {
                if (!$this->_isHauledTier($typeId, $commoditiesByTypeId)) {
                    continue;
                }
                $this->_initFlowNode($nodes, $typeId, $commoditiesByTypeId, $stockByTypeId);
                $nodes[$typeId]['consumedPerHour'] += $rate;
            }
            foreach ($flow['edgeRates'] as $fromTypeId => $targets) {
                if (!$this->_isHauledTier($fromTypeId, $commoditiesByTypeId)) {
                    continue;
                }
                foreach ($targets as $toTypeId => $rate) {
                    $edges[$fromTypeId . '-' . $toTypeId] = [
                        'fromTypeId' => $fromTypeId,
                        'toTypeId' => $toTypeId,
                        'perHour' => ($edges[$fromTypeId . '-' . $toTypeId]['perHour'] ?? 0) + $rate,
                    ];
                }
            }
        }

        $nodes = array_values($nodes);
        usort($nodes, fn(array $first, array $second) => [$first['tier'], $first['name']] <=> [$second['tier'], $second['name']]);

        return ['nodes' => $nodes, 'edges' => array_values($edges)];
    }

    /**
     * @param array<int, array{name: string, tier: int, volume?: float}> $commoditiesByTypeId
     */
    private function _isHauledTier(int $typeId, array $commoditiesByTypeId): bool
    {
        return ($commoditiesByTypeId[$typeId]['tier'] ?? 0) > 0;
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param array<int, array{name: string, tier: int, volume?: float}> $commoditiesByTypeId
     * @param array<int, int> $stockByTypeId
     */
    private function _initFlowNode(array &$nodes, int $typeId, array $commoditiesByTypeId, array $stockByTypeId): void
    {
        if (isset($nodes[$typeId])) {
            return;
        }

        $nodes[$typeId] = [
            'typeId' => $typeId,
            'name' => $commoditiesByTypeId[$typeId]['name'] ?? (string)$typeId,
            'tier' => $commoditiesByTypeId[$typeId]['tier'] ?? 0,
            'producedPerHour' => 0.0,
            'consumedPerHour' => 0.0,
            'stock' => $stockByTypeId[$typeId] ?? 0,
            'planets' => 0,
            'factories' => 0,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $materials
     * @param array<int, array{name: string, tier: int, volume?: float}> $commoditiesByTypeId
     * @param array<int, int> $stockByTypeId
     */
    private function _initMaterial(array &$materials, int $typeId, array $commoditiesByTypeId, array $stockByTypeId): void
    {
        if (isset($materials[$typeId])) {
            return;
        }

        $materials[$typeId] = [
            'typeId' => $typeId,
            'name' => $commoditiesByTypeId[$typeId]['name'] ?? (string)$typeId,
            'tier' => $commoditiesByTypeId[$typeId]['tier'] ?? 0,
            'producedPerHour' => 0.0,
            'consumedPerHour' => 0.0,
            'stock' => $stockByTypeId[$typeId] ?? 0,
            'producers' => [],
            'consumers' => [],
        ];
    }

    /**
     * @param array<string, mixed> $flow
     * @return array{characterId: int, characterName: string, planetId: int, planetName: string, planetType: string}
     */
    private function _planetReference(array $flow): array
    {
        return [
            'characterId' => $flow['characterId'],
            'characterName' => $flow['characterName'],
            'planetId' => $flow['planetId'],
            'planetName' => $flow['planetName'],
            'planetType' => $flow['planetType'],
        ];
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    private function _sortByRate(array $entries): array
    {
        usort($entries, fn(array $first, array $second) => $second['perHour'] <=> $first['perHour']);

        return $entries;
    }

    // Deliveries are grouped by launchpad, so a hauler can unload pad by pad
    private function _launchpadSortKey(array $delivery): array
    {
        $firstLaunchpad = $delivery['launchpads'][0]['label'] ?? 'zzz';

        return [$firstLaunchpad, $delivery['name']];
    }
}
