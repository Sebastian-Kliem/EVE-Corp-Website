<?php

namespace App\Service\Pi;

use App\Entity\EveCharacter;
use App\Entity\EveCharacterPi;
use App\Entity\User;
use App\Service\SdeService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Validates PI plans and evaluates them with the same calculation as the live layouts.
 */
class PiPlanService
{
    private const MAX_PLANETS = 200;
    private const MAX_LINES_PER_PLANET = 20;
    private const MAX_FACTORIES_PER_LINE = 200;
    private const MAX_NAME_LENGTH = 100;
    private const SECONDS_PER_HOUR = 3600;

    /** @var array<int, array<string, mixed>>|null */
    private ?array $schematics = null;
    /** @var array<int, array{name: string, tier: int, volume: float}>|null */
    private ?array $commodities = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SdeService $sdeService,
        private readonly PiSdeCatalog $catalog,
        private readonly PiLogisticsCalculator $calculator
    ) {}

    /**
     * Everything the planner needs to build and check lines in the browser.
     *
     * @return array<string, mixed>
     */
    public function getCatalog(User $user): array
    {
        $commodities = [];
        foreach ($this->_getCommodities() as $typeId => $commodity) {
            $commodities[] = ['typeId' => $typeId] + $commodity;
        }

        $schematics = [];
        foreach ($this->_getSchematics() as $outputTypeId => $schematic) {
            $schematics[] = $schematic + ['tier' => $this->_getCommodities()[$outputTypeId]['tier'] ?? 0];
        }

        $characterNames = [];
        foreach ($this->entityManager->getRepository(EveCharacter::class)->findBy(['user' => $user]) as $character) {
            $characterNames[] = (string)$character->getName();
        }
        sort($characterNames, SORT_NATURAL | SORT_FLAG_CASE);

        return [
            'commodities' => $commodities,
            'schematics' => $schematics,
            'planetResources' => $this->catalog->getPlanetResources(),
            'characterNames' => $characterNames,
        ];
    }

    /**
     * Cleans planet entries sent by the browser, unknown products and invalid values are dropped.
     *
     * @param mixed $planets
     * @return list<array{id: string, planetId: ?int, planetName: string, planetType: string, solarSystemName: string, characterName: string, lines: list<array{typeId: int, factories: int}>}>
     */
    public function normalizePlanets(mixed $planets): array
    {
        if (!is_array($planets)) {
            return [];
        }

        $normalized = [];
        foreach (array_slice(array_values($planets), 0, self::MAX_PLANETS) as $index => $planet) {
            if (!is_array($planet)) {
                continue;
            }
            $entryId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($planet['id'] ?? ''));
            $planetId = isset($planet['planetId']) && is_numeric($planet['planetId']) && (int)$planet['planetId'] > 0 ? (int)$planet['planetId'] : null;
            $normalized[] = [
                'id' => $entryId !== '' && $entryId !== null ? substr($entryId, 0, 40) : 'planet-' . $index,
                'planetId' => $planetId,
                'planetName' => $this->_cleanText($planet['planetName'] ?? '') ?: 'Planet',
                'planetType' => preg_replace('/[^a-z_]/', '', strtolower((string)($planet['planetType'] ?? ''))) ?: 'unknown',
                'solarSystemName' => $this->_cleanText($planet['solarSystemName'] ?? ''),
                'characterName' => $this->_cleanText($planet['characterName'] ?? ''),
                'lines' => $this->_normalizeLines($planet['lines'] ?? []),
            ];
        }

        return $normalized;
    }

    /**
     * @param list<array{id: string, planetId: ?int, planetName: string, planetType: string, solarSystemName: string, characterName: string, lines: list<array{typeId: int, factories: int}>}> $planets
     * @return array<string, mixed>
     */
    public function evaluate(array $planets): array
    {
        $result = $this->calculator->calculate($this->_toCalculatorInput($planets), $this->_getCommodities(), []);

        $planetChecks = [];
        foreach ($planets as $planet) {
            $planetChecks[$planet['id']] = $this->_checkPlanet($planet);
        }
        $result['planets'] = $planetChecks;

        return $result;
    }

    /**
     * Plan entries built from the synced layouts of all characters of the user.
     *
     * @return list<array{id: string, planetId: ?int, planetName: string, planetType: string, solarSystemName: string, characterName: string, lines: list<array{typeId: int, factories: int}>}>
     */
    public function buildPlanetsFromCurrentLayouts(User $user): array
    {
        $planets = [];
        foreach ($this->entityManager->getRepository(EveCharacter::class)->findBy(['user' => $user]) as $character) {
            $piEntry = $this->entityManager->getRepository(EveCharacterPi::class)->findOneBy(['character' => $character]);
            if ($piEntry === null) {
                continue;
            }
            foreach ($piEntry->getPiData()['planets'] ?? [] as $planet) {
                $planets[] = [
                    'id' => sprintf('p%d-c%d', (int)($planet['planet_id'] ?? 0), (int)$character->getId()),
                    'planetId' => (int)($planet['planet_id'] ?? 0) ?: null,
                    'planetName' => (string)($planet['name'] ?? 'Planet'),
                    'planetType' => (string)($planet['type'] ?? 'unknown'),
                    'solarSystemName' => (string)($planet['solar_system_name'] ?? ''),
                    'characterName' => (string)$character->getName(),
                    'lines' => $this->_countFactoryLines($planet['pins'] ?? []),
                ];
            }
        }

        usort($planets, fn(array $first, array $second) => [$first['planetName'], $first['characterName']] <=> [$second['planetName'], $second['characterName']]);

        return $this->normalizePlanets($planets);
    }

    /**
     * @param list<array<string, mixed>> $pins
     * @return list<array{typeId: int, factories: int}>
     */
    private function _countFactoryLines(array $pins): array
    {
        $factoriesByOutput = [];
        foreach ($pins as $pin) {
            foreach ($pin['factory_info']['outputs'] ?? [] as $output) {
                $typeId = (int)$output['type_id'];
                $factoriesByOutput[$typeId] = ($factoriesByOutput[$typeId] ?? 0) + 1;
            }
        }

        $lines = [];
        foreach ($factoriesByOutput as $typeId => $factories) {
            $lines[] = ['typeId' => $typeId, 'factories' => $factories];
        }
        usort($lines, fn(array $first, array $second) => ($this->_getCommodities()[$first['typeId']]['tier'] ?? 0) <=> ($this->_getCommodities()[$second['typeId']]['tier'] ?? 0));

        return $lines;
    }

    /**
     * @return list<array{typeId: int, factories: int}>
     */
    private function _normalizeLines(mixed $lines): array
    {
        if (!is_array($lines)) {
            return [];
        }

        $schematics = $this->_getSchematics();
        $factoriesByType = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                continue;
            }
            $typeId = (int)($line['typeId'] ?? 0);
            $factories = (int)($line['factories'] ?? 0);
            if (!isset($schematics[$typeId]) || $factories <= 0) {
                continue;
            }
            $factoriesByType[$typeId] = min(self::MAX_FACTORIES_PER_LINE, ($factoriesByType[$typeId] ?? 0) + $factories);
        }

        $normalized = [];
        foreach (array_slice($factoriesByType, 0, self::MAX_LINES_PER_PLANET, true) as $typeId => $factories) {
            $normalized[] = ['typeId' => $typeId, 'factories' => $factories];
        }

        return $normalized;
    }

    /**
     * Plan entries in the layout format of the synced PI data, one factory pin per planned factory.
     *
     * @param list<array<string, mixed>> $planets
     * @return list<array{characterId: int, characterName: string, planets: list<array<string, mixed>>}>
     */
    private function _toCalculatorInput(array $planets): array
    {
        $schematics = $this->_getSchematics();
        $charactersByName = [];
        foreach ($planets as $planet) {
            $characterName = $planet['characterName'] !== '' ? $planet['characterName'] : 'Ohne Charakter';
            if (!isset($charactersByName[$characterName])) {
                $charactersByName[$characterName] = ['characterId' => count($charactersByName) + 1, 'characterName' => $characterName, 'planets' => []];
            }

            $pins = [];
            foreach ($planet['lines'] as $line) {
                $schematic = $schematics[$line['typeId']];
                $factoryInfo = $this->_toFactoryInfo($schematic);
                for ($factory = 0; $factory < $line['factories']; $factory++) {
                    $pins[] = ['category' => 'factory', 'factory_info' => $factoryInfo];
                }
            }

            $charactersByName[$characterName]['planets'][] = [
                'planet_id' => $planet['planetId'] ?? 0,
                'name' => $planet['planetName'],
                'type' => $planet['planetType'],
                'pins' => $pins,
            ];
        }

        return array_values($charactersByName);
    }

    /**
     * @param array<string, mixed> $schematic
     * @return array{cycle_time: int, inputs: list<array{type_id: int, quantity: int}>, outputs: list<array{type_id: int, quantity: int}>}
     */
    private function _toFactoryInfo(array $schematic): array
    {
        $inputs = [];
        foreach ($schematic['inputs'] as $input) {
            $inputs[] = ['type_id' => $input['typeId'], 'quantity' => $input['quantity']];
        }

        return [
            'cycle_time' => $schematic['cycleTime'],
            'inputs' => $inputs,
            'outputs' => [['type_id' => $schematic['outputTypeId'], 'quantity' => $schematic['outputQuantity']]],
        ];
    }

    /**
     * Raw resources the planet must extract and products its planet type cannot build.
     *
     * @param array{planetType: string, lines: list<array{typeId: int, factories: int}>} $planet
     * @return array{rawMaterials: list<array{typeId: int, name: string, perHour: float, available: bool}>, warnings: list<string>}
     */
    private function _checkPlanet(array $planet): array
    {
        $schematics = $this->_getSchematics();
        $commodities = $this->_getCommodities();
        $availableResources = $this->catalog->getPlanetResources()[$planet['planetType']] ?? [];

        $rawRates = [];
        $warnings = [];
        foreach ($planet['lines'] as $line) {
            $schematic = $schematics[$line['typeId']];
            if (!in_array($planet['planetType'], $schematic['planetTypes'], true)) {
                $warnings[] = sprintf('%s kann auf diesem Planetentyp nicht hergestellt werden.', $schematic['name']);
            }
            $cyclesPerHour = self::SECONDS_PER_HOUR / $schematic['cycleTime'];
            foreach ($schematic['inputs'] as $input) {
                if (($commodities[$input['typeId']]['tier'] ?? -1) === 0) {
                    $rawRates[$input['typeId']] = ($rawRates[$input['typeId']] ?? 0) + $input['quantity'] * $cyclesPerHour * $line['factories'];
                }
            }
        }

        $rawMaterials = [];
        foreach ($rawRates as $typeId => $rate) {
            $available = in_array($typeId, $availableResources, true);
            $rawMaterials[] = ['typeId' => $typeId, 'name' => $commodities[$typeId]['name'] ?? (string)$typeId, 'perHour' => $rate, 'available' => $available];
            if (!$available) {
                $warnings[] = sprintf('%s ist auf diesem Planetentyp nicht abbaubar.', $commodities[$typeId]['name'] ?? $typeId);
            }
        }

        return ['rawMaterials' => $rawMaterials, 'warnings' => $warnings];
    }

    private function _cleanText(mixed $value): string
    {
        return mb_substr(trim(strip_tags((string)$value)), 0, self::MAX_NAME_LENGTH);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function _getSchematics(): array
    {
        return $this->schematics ??= $this->catalog->getSchematics();
    }

    /**
     * @return array<int, array{name: string, tier: int, volume: float}>
     */
    private function _getCommodities(): array
    {
        if ($this->commodities === null) {
            $this->commodities = [];
            foreach ($this->sdeService->getPlanetaryCommodities() as $commodity) {
                $this->commodities[$commodity['typeId']] = ['name' => $commodity['name'], 'tier' => $commodity['tier'], 'volume' => $commodity['volume']];
            }
        }

        return $this->commodities;
    }
}
