<?php

namespace App\Service\Pi;

/**
 * Derives the hauling plan between planets from synced PI layouts:
 * what each planet produces beyond its own use (export) and what its factories need from outside (import).
 * Raw resources (P0) are extracted and processed on the same planet and are not part of the plan.
 * Factories only run as far as extractors and local factories supply them; materials fed in through a launchpad are hauled in full.
 */
class PiLogisticsCalculator
{
    private const SECONDS_PER_HOUR = 3600;
    // Rates below this are rounding noise of the per-hour conversion and the supply limit
    private const MIN_RATE_PER_HOUR = 0.05;
    private const MAX_SUPPLY_ITERATIONS = 200;
    private const SUPPLY_TOLERANCE = 0.000001;
    // Keeps idle factories in the share calculation, so they can pick up again
    private const MIN_UTILIZATION_WEIGHT = 0.001;

    /**
     * @param list<array{characterId: int, characterName: string, planets: list<array<string, mixed>>}> $characters
     * @param array<int, array{name: string, tier: int, volume?: float}> $commoditiesByTypeId
     * @param array<int, int> $stockByTypeId stored quantity per type
     * @param bool $importsNeedLaunchpad synced layouts only import what a launchpad feeds to factories, plans import anything
     * @return array{materials: list<array<string, mixed>>, destinations: list<array<string, mixed>>, flow: array{nodes: list<array<string, mixed>>, edges: list<array{fromTypeId: int, toTypeId: int, perHour: float}>}}
     */
    public function calculate(array $characters, array $commoditiesByTypeId, array $stockByTypeId, bool $importsNeedLaunchpad = false): array
    {
        $planets = [];
        foreach ($characters as $character) {
            foreach ($character['planets'] as $planet) {
                $factories = $this->_collectFactories($planet);
                $planets[] = [
                    'character' => $character,
                    'planet' => $planet,
                    'factories' => $factories,
                    'extraction' => $this->_collectExtraction($planet),
                    'importableTypeIds' => $importsNeedLaunchpad ? $this->_collectImportableTypeIds($planet, $factories) : null,
                ];
            }
        }
        $this->_limitFactoriesBySupply($planets, $commoditiesByTypeId);

        $planetFlows = [];
        foreach ($planets as $planetEntry) {
            $planetFlows[] = $this->_buildPlanetFlow($planetEntry, $commoditiesByTypeId);
        }

        return [
            'materials' => $this->_buildMaterials($planetFlows, $commoditiesByTypeId, $stockByTypeId),
            'destinations' => $this->_buildDestinations($planetFlows, $commoditiesByTypeId, $stockByTypeId),
            'flow' => $this->_buildFlow($planetFlows, $commoditiesByTypeId, $stockByTypeId),
        ];
    }

    /**
     * Factories of a planet with their full-capacity rates per hour.
     *
     * @param array<string, mixed> $planet
     * @return list<array{inputs: array<int, float>, outputs: array<int, float>, utilization: float}>
     */
    private function _collectFactories(array $planet): array
    {
        $factories = [];
        foreach ($planet['pins'] ?? [] as $pin) {
            $factoryInfo = $pin['factory_info'] ?? null;
            if (!is_array($factoryInfo) || (int)($factoryInfo['cycle_time'] ?? 0) <= 0) {
                continue;
            }
            $cyclesPerHour = self::SECONDS_PER_HOUR / (int)$factoryInfo['cycle_time'];
            $factory = ['inputs' => [], 'outputs' => [], 'utilization' => 1.0];
            foreach ($factoryInfo['outputs'] ?? [] as $output) {
                $factory['outputs'][(int)$output['type_id']] = ($factory['outputs'][(int)$output['type_id']] ?? 0) + (int)$output['quantity'] * $cyclesPerHour;
            }
            foreach ($factoryInfo['inputs'] ?? [] as $input) {
                $factory['inputs'][(int)$input['type_id']] = ($factory['inputs'][(int)$input['type_id']] ?? 0) + (int)$input['quantity'] * $cyclesPerHour;
            }
            $factories[] = $factory;
        }

        return $factories;
    }

    /**
     * Raw resource output of the planet's extractors per hour.
     *
     * @param array<string, mixed> $planet
     * @return array<int, float>
     */
    private function _collectExtraction(array $planet): array
    {
        $extraction = [];
        foreach ($planet['pins'] ?? [] as $pin) {
            $extractorInfo = $pin['extractor_info'] ?? null;
            if (!is_array($extractorInfo) || (int)($extractorInfo['cycle_time'] ?? 0) <= 0 || (int)($extractorInfo['product_type_id'] ?? 0) <= 0) {
                continue;
            }
            $typeId = (int)$extractorInfo['product_type_id'];
            $extraction[$typeId] = ($extraction[$typeId] ?? 0) + (int)($extractorInfo['qty_per_cycle'] ?? 0) * self::SECONDS_PER_HOUR / (int)$extractorInfo['cycle_time'];
        }

        return $extraction;
    }

    /**
     * Materials that a launchpad hands to factories and the planet does not make itself, keyed by type.
     * Own products routed through a launchpad are a planet-internal chain, not a delivery.
     *
     * @param array<string, mixed> $planet
     * @param list<array{inputs: array<int, float>, outputs: array<int, float>, utilization: float}> $factories
     * @return array<int, true>
     */
    private function _collectImportableTypeIds(array $planet, array $factories): array
    {
        $typeIds = [];
        foreach ($planet['pins'] ?? [] as $pin) {
            if (($pin['category'] ?? '') !== 'launchpad') {
                continue;
            }
            foreach ($pin['supplied_inputs'] ?? [] as $suppliedInput) {
                $typeIds[(int)$suppliedInput['material_id']] = true;
            }
        }
        foreach ($factories as $factory) {
            foreach (array_keys($factory['outputs']) as $outputTypeId) {
                unset($typeIds[$outputTypeId]);
            }
        }

        return $typeIds;
    }

    /**
     * Lowers each factory's utilization until it only uses what is actually supplied.
     * Local inputs are shared among factories in proportion to their demand, imported ones are delivered in full.
     *
     * @param list<array<string, mixed>> $planets
     * @param array<int, array{name: string, tier: int, volume?: float}> $commoditiesByTypeId
     */
    private function _limitFactoriesBySupply(array &$planets, array $commoditiesByTypeId): void
    {
        for ($iteration = 0; $iteration < self::MAX_SUPPLY_ITERATIONS; $iteration++) {
            $balances = [];
            foreach ($planets as $planetIndex => $planetEntry) {
                $balances[$planetIndex] = $this->_planetBalance($planetEntry);
            }

            $largestChange = 0.0;
            foreach ($planets as $planetIndex => &$planetEntry) {
                foreach ($planetEntry['factories'] as &$factory) {
                    $weight = max($factory['utilization'], self::MIN_UTILIZATION_WEIGHT);
                    $utilization = 1.0;
                    foreach ($factory['inputs'] as $typeId => $fullRate) {
                        $demand = $balances[$planetIndex]['demand'][$typeId];
                        $supply = $this->_supply($balances[$planetIndex], $planetEntry, $typeId, $commoditiesByTypeId);
                        $utilization = min($utilization, $weight * $supply / $demand);
                    }
                    $largestChange = max($largestChange, abs($utilization - $factory['utilization']));
                    $factory['utilization'] = $utilization;
                }
                unset($factory);
            }
            unset($planetEntry);

            if ($largestChange < self::SUPPLY_TOLERANCE) {
                return;
            }
        }
    }

    /**
     * Production and weighted demand per material of one planet at the current utilization.
     *
     * @param array<string, mixed> $planetEntry
     * @return array{produced: array<int, float>, demand: array<int, float>}
     */
    private function _planetBalance(array $planetEntry): array
    {
        $produced = $planetEntry['extraction'];
        $demand = [];
        foreach ($planetEntry['factories'] as $factory) {
            foreach ($factory['outputs'] as $typeId => $fullRate) {
                $produced[$typeId] = ($produced[$typeId] ?? 0) + $fullRate * $factory['utilization'];
            }
            $weight = max($factory['utilization'], self::MIN_UTILIZATION_WEIGHT);
            foreach ($factory['inputs'] as $typeId => $fullRate) {
                $demand[$typeId] = ($demand[$typeId] ?? 0) + $fullRate * $weight;
            }
        }

        return ['produced' => $produced, 'demand' => $demand];
    }

    /**
     * What a planet gets of one material: its own production, or all it needs when the material is hauled in.
     * P0 is not hauled, unless the planet does not extract it at all.
     *
     * @param array{produced: array<int, float>, demand: array<int, float>} $balance
     * @param array<string, mixed> $planetEntry
     * @param array<int, array{name: string, tier: int, volume?: float}> $commoditiesByTypeId
     */
    private function _supply(array $balance, array $planetEntry, int $typeId, array $commoditiesByTypeId): float
    {
        $produced = $balance['produced'][$typeId] ?? 0.0;
        $demand = $balance['demand'][$typeId];
        if (($commoditiesByTypeId[$typeId]['tier'] ?? 0) === 0) {
            return isset($planetEntry['extraction'][$typeId]) || $produced > 0 ? $produced : $demand;
        }

        return $this->_canImport($planetEntry, $typeId) ? max($produced, $demand) : $produced;
    }

    /**
     * @param array<string, mixed> $planetEntry
     */
    private function _canImport(array $planetEntry, int $typeId): bool
    {
        return $planetEntry['importableTypeIds'] === null || isset($planetEntry['importableTypeIds'][$typeId]);
    }

    /**
     * Net rate per material of one planet at the actual utilization plus the launchpads its imports are fed into.
     *
     * @param array<string, mixed> $planetEntry
     * @param array<int, array{name: string, tier: int, volume?: float}> $commoditiesByTypeId
     * @return array<string, mixed>
     */
    private function _buildPlanetFlow(array $planetEntry, array $commoditiesByTypeId): array
    {
        $character = $planetEntry['character'];
        $planet = $planetEntry['planet'];
        $netRates = [];
        $factoryCounts = [];
        $producedRates = [];
        $consumedRates = [];
        $capacityProducedRates = [];
        $capacityConsumedRates = [];
        $edgeRates = [];
        foreach ($planetEntry['factories'] as $factory) {
            $utilization = $factory['utilization'];
            foreach ($factory['outputs'] as $typeId => $fullRate) {
                $netRates[$typeId] = ($netRates[$typeId] ?? 0) + $fullRate * $utilization;
                $producedRates[$typeId] = ($producedRates[$typeId] ?? 0) + $fullRate * $utilization;
                $capacityProducedRates[$typeId] = ($capacityProducedRates[$typeId] ?? 0) + $fullRate;
                $factoryCounts[$typeId] = ($factoryCounts[$typeId] ?? 0) + 1;
            }
            foreach ($factory['inputs'] as $typeId => $fullRate) {
                $netRates[$typeId] = ($netRates[$typeId] ?? 0) - $fullRate * $utilization;
                $consumedRates[$typeId] = ($consumedRates[$typeId] ?? 0) + $fullRate * $utilization;
                $capacityConsumedRates[$typeId] = ($capacityConsumedRates[$typeId] ?? 0) + $fullRate;
                foreach (array_keys($factory['outputs']) as $outputTypeId) {
                    $edgeRates[$typeId][$outputTypeId] = ($edgeRates[$typeId][$outputTypeId] ?? 0) + $fullRate * $utilization;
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
            } elseif ($rate < -self::MIN_RATE_PER_HOUR && $this->_canImport($planetEntry, $typeId)) {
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
            'capacityProducedRates' => $capacityProducedRates,
            'capacityConsumedRates' => $capacityConsumedRates,
            'edgeRates' => $edgeRates,
            'launchpadsByTypeId' => $this->_mapLaunchpads($planet, 'supplied_inputs'),
            'outputLaunchpadsByTypeId' => $this->_mapLaunchpads($planet, 'received_outputs'),
        ];
    }

    /**
     * Launchpads keyed by the material they hand to factories (supplied_inputs) or receive from them (received_outputs).
     * Storages only buffer on the planet.
     *
     * @param array<string, mixed> $planet
     * @return array<int, list<array{pinId: string, label: string}>>
     */
    private function _mapLaunchpads(array $planet, string $routeKey): array
    {
        $launchpadsByTypeId = [];
        foreach ($planet['pins'] ?? [] as $pin) {
            if (($pin['category'] ?? '') !== 'launchpad') {
                continue;
            }
            $pinId = (string)$pin['pin_id'];
            $label = 'Launchpad ' . PiPinDesignator::fromPinId($pinId);
            foreach ($pin[$routeKey] ?? [] as $route) {
                $launchpadsByTypeId[(int)$route['material_id']][$pinId] = ['pinId' => $pinId, 'label' => $label];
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
                    'volume' => $commoditiesByTypeId[$typeId]['volume'] ?? 0.0,
                    'launchpads' => $flow['outputLaunchpadsByTypeId'][$typeId] ?? [],
                ];
            }

            $destinations[] = $this->_planetReference($flow) + ['deliveries' => $deliveries, 'products' => $products];
        }

        usort($destinations, fn(array $first, array $second) => [$first['characterName'], $first['planetName']] <=> [$second['characterName'], $second['planetName']]);

        return $destinations;
    }

    /**
     * Total production and consumption per material including what is processed on the same planet,
     * actual and at full capacity,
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
                $nodes[$typeId]['producedAtCapacityPerHour'] += $flow['capacityProducedRates'][$typeId];
                $nodes[$typeId]['planets']++;
                $nodes[$typeId]['factories'] += $flow['factoryCounts'][$typeId] ?? 0;
            }
            foreach ($flow['consumedRates'] as $typeId => $rate) {
                if (!$this->_isHauledTier($typeId, $commoditiesByTypeId)) {
                    continue;
                }
                $this->_initFlowNode($nodes, $typeId, $commoditiesByTypeId, $stockByTypeId);
                $nodes[$typeId]['consumedPerHour'] += $rate;
                $nodes[$typeId]['consumedAtCapacityPerHour'] += $flow['capacityConsumedRates'][$typeId];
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
            'producedAtCapacityPerHour' => 0.0,
            'consumedAtCapacityPerHour' => 0.0,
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
