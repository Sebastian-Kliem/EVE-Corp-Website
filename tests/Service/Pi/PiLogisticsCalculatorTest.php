<?php

namespace App\Tests\Service\Pi;

use App\Service\Pi\PiLogisticsCalculator;
use PHPUnit\Framework\TestCase;

class PiLogisticsCalculatorTest extends TestCase
{
    private const NOBLE_METALS = 2270;
    private const PRECIOUS_METALS = 2399;
    private const BIOFUELS = 2396;
    private const BIOCELLS = 2329;

    private const COMMODITIES = [
        self::NOBLE_METALS => ['name' => 'Noble Metals', 'tier' => 0, 'volume' => 0.005],
        self::PRECIOUS_METALS => ['name' => 'Precious Metals', 'tier' => 1, 'volume' => 0.19],
        self::BIOFUELS => ['name' => 'Biofuels', 'tier' => 1, 'volume' => 0.19],
        self::BIOCELLS => ['name' => 'Biocells', 'tier' => 2, 'volume' => 0.75],
    ];

    private const LAUNCHPAD_PIN_ID = '1052735406964';

    public function testDerivesExportsAndImportsBetweenPlanets(): void
    {
        $result = (new PiLogisticsCalculator())->calculate($this->_characters(), self::COMMODITIES, [self::PRECIOUS_METALS => 5000]);

        $materialsByName = [];
        foreach ($result['materials'] as $material) {
            $materialsByName[$material['name']] = $material;
        }

        // P0 is processed where it is extracted
        $this->assertArrayNotHasKey('Noble Metals', $materialsByName);

        $precious = $materialsByName['Precious Metals'];
        $this->assertEqualsWithDelta(80.0, $precious['producedPerHour'], 0.001);
        $this->assertEqualsWithDelta(40.0, $precious['consumedPerHour'], 0.001);
        $this->assertEqualsWithDelta(40.0, $precious['balancePerHour'], 0.001);
        $this->assertSame(5000, $precious['stock']);
        $this->assertSame('Extractor Planet', $precious['producers'][0]['planetName']);
        $this->assertSame(2, $precious['producers'][0]['factories']);
        $this->assertSame('Launchpad 7A-CHW', $precious['consumers'][0]['launchpads'][0]['label']);

        $this->assertSame([], $materialsByName['Biocells']['consumers']);
        $this->assertEqualsWithDelta(-40.0, $materialsByName['Biofuels']['balancePerHour'], 0.001);
    }

    public function testListsOnlyPlanetsWithImportsAsDestinations(): void
    {
        $destinations = (new PiLogisticsCalculator())->calculate($this->_characters(), self::COMMODITIES, [])['destinations'];

        $this->assertCount(1, $destinations);
        $this->assertSame('Factory Planet', $destinations[0]['planetName']);
        $this->assertSame(['Biofuels', 'Precious Metals'], array_column($destinations[0]['deliveries'], 'name'));
        $this->assertSame(0.19, $destinations[0]['deliveries'][0]['volume']);
        $this->assertSame(['Biocells'], array_column($destinations[0]['products'], 'name'));
    }

    public function testFlowCountsAllProductionIncludingPlanetInternalUse(): void
    {
        $flow = (new PiLogisticsCalculator())->calculate($this->_characters(), self::COMMODITIES, [])['flow'];

        $nodesByName = [];
        foreach ($flow['nodes'] as $node) {
            $nodesByName[$node['name']] = $node;
        }

        // Sorted by tier, then name
        $this->assertSame(['Biofuels', 'Precious Metals', 'Biocells'], array_keys($nodesByName));
        $this->assertEqualsWithDelta(80.0, $nodesByName['Precious Metals']['producedPerHour'], 0.001);
        $this->assertSame(1, $nodesByName['Precious Metals']['planets']);
        $this->assertSame(2, $nodesByName['Precious Metals']['factories']);
        $this->assertEqualsWithDelta(0.0, $nodesByName['Biofuels']['producedPerHour'], 0.001);

        // P0 inputs do not create edges
        $this->assertCount(2, $flow['edges']);
        foreach ($flow['edges'] as $edge) {
            $this->assertSame(self::BIOCELLS, $edge['toTypeId']);
            $this->assertEqualsWithDelta(40.0, $edge['perHour'], 0.001);
        }
    }

    public function testIntermediateProductsUsedOnTheSamePlanetAreNotHauled(): void
    {
        $planet = $this->_planet(1, 'Self Contained', [
            $this->_factory('1', 1800, [[self::NOBLE_METALS, 3000]], [[self::PRECIOUS_METALS, 20]]),
            $this->_factory('3', 3600, [[self::PRECIOUS_METALS, 40]], [[self::BIOCELLS, 5]]),
        ]);

        $result = (new PiLogisticsCalculator())->calculate([['characterId' => 1, 'characterName' => 'Alt', 'planets' => [$planet]]], self::COMMODITIES, []);

        $this->assertSame([], $result['destinations']);
        $this->assertSame(['Biocells'], array_column($result['materials'], 'name'));
    }

    public function testFactoriesAreLimitedByExtractorOutput(): void
    {
        $planet = $this->_planet(1, 'Small Extractor', [
            ['pin_id' => '5', 'category' => 'extractor', 'extractor_info' => ['product_type_id' => self::NOBLE_METALS, 'cycle_time' => 1800, 'qty_per_cycle' => 1500]],
            $this->_factory('1', 1800, [[self::NOBLE_METALS, 3000]], [[self::PRECIOUS_METALS, 20]]),
        ]);

        $flow = (new PiLogisticsCalculator())->calculate([['characterId' => 1, 'characterName' => 'Alt', 'planets' => [$planet]]], self::COMMODITIES, [])['flow'];

        $this->assertEqualsWithDelta(20.0, $flow['nodes'][0]['producedPerHour'], 0.001);
        $this->assertEqualsWithDelta(40.0, $flow['nodes'][0]['producedAtCapacityPerHour'], 0.001);
    }

    public function testMaterialsFedByLaunchpadAreHauledInFull(): void
    {
        $characters = $this->_characters();
        $factoryPins = &$characters[1]['planets'][0]['pins'];
        for ($index = 0; $index < 3; $index++) {
            $factoryPins[] = $this->_factory('3' . $index, 3600, [[self::BIOFUELS, 40], [self::PRECIOUS_METALS, 40]], [[self::BIOCELLS, 5]]);
        }
        unset($factoryPins);

        $result = (new PiLogisticsCalculator())->calculate($characters, self::COMMODITIES, [], true);

        $nodesByName = [];
        foreach ($result['flow']['nodes'] as $node) {
            $nodesByName[$node['name']] = $node;
        }

        // Four factories need 160 Precious Metals, the rest of the 80 produced comes from stock
        $this->assertEqualsWithDelta(160.0, $nodesByName['Precious Metals']['consumedPerHour'], 0.001);
        $this->assertEqualsWithDelta(20.0, $nodesByName['Biocells']['producedPerHour'], 0.001);
        $this->assertSame(['Biofuels', 'Precious Metals'], array_column($result['destinations'][0]['deliveries'], 'name'));
        $this->assertEqualsWithDelta(160.0, $result['destinations'][0]['deliveries'][1]['perHour'], 0.001);
    }

    public function testPlanetsMakingTheirOwnInputsDoNotImport(): void
    {
        $planet = $this->_planet(3, 'Self Contained', [
            ['pin_id' => '5', 'category' => 'extractor', 'extractor_info' => ['product_type_id' => self::NOBLE_METALS, 'cycle_time' => 1800, 'qty_per_cycle' => 1500]],
            $this->_factory('1', 1800, [[self::NOBLE_METALS, 3000]], [[self::PRECIOUS_METALS, 20]]),
            $this->_factory('2', 3600, [[self::PRECIOUS_METALS, 40]], [[self::BIOCELLS, 5]]),
            ['pin_id' => '9', 'category' => 'storage', 'supplied_inputs' => [['material_id' => self::PRECIOUS_METALS, 'quantity' => 40]]],
            // Own product routed through a launchpad stays on the planet
            ['pin_id' => '8', 'category' => 'launchpad', 'supplied_inputs' => [['material_id' => self::PRECIOUS_METALS, 'quantity' => 40]]],
        ]);
        $characters = $this->_characters();
        $characters[] = ['characterId' => 3, 'characterName' => 'Alt', 'planets' => [$planet]];

        $result = (new PiLogisticsCalculator())->calculate($characters, self::COMMODITIES, [], true);

        // Extractor gives 20 Precious Metals per hour, so the factory runs at half and nothing is hauled there
        $this->assertSame(['Factory Planet'], array_column($result['destinations'], 'planetName'));
        foreach ($result['flow']['nodes'] as $node) {
            if ($node['name'] === 'Biocells') {
                $this->assertEqualsWithDelta(7.5, $node['producedPerHour'], 0.001);
            }
        }
    }

    public function testProductsCarryTheLaunchpadsTheyAreRoutedTo(): void
    {
        $characters = $this->_characters();
        $characters[1]['planets'][0]['pins'][1]['received_outputs'] = [['material_id' => self::BIOCELLS, 'quantity' => 5]];

        $products = (new PiLogisticsCalculator())->calculate($characters, self::COMMODITIES, [], true)['destinations'][0]['products'];

        $this->assertSame('Launchpad 7A-CHW', $products[0]['launchpads'][0]['label']);
        $this->assertSame(0.75, $products[0]['volume']);
    }

    private function _characters(): array
    {
        $extractorPlanet = $this->_planet(1, 'Extractor Planet', [
            $this->_factory('10', 1800, [[self::NOBLE_METALS, 3000]], [[self::PRECIOUS_METALS, 20]]),
            $this->_factory('11', 1800, [[self::NOBLE_METALS, 3000]], [[self::PRECIOUS_METALS, 20]]),
        ]);

        $factoryPlanet = $this->_planet(2, 'Factory Planet', [
            $this->_factory('20', 3600, [[self::BIOFUELS, 40], [self::PRECIOUS_METALS, 40]], [[self::BIOCELLS, 5]]),
            [
                'pin_id' => self::LAUNCHPAD_PIN_ID,
                'category' => 'launchpad',
                'factory_info' => null,
                'supplied_inputs' => [
                    ['material_id' => self::BIOFUELS, 'quantity' => 40],
                    ['material_id' => self::PRECIOUS_METALS, 'quantity' => 40],
                ],
            ],
        ]);

        return [
            ['characterId' => 1, 'characterName' => 'Hauler Alt', 'planets' => [$extractorPlanet]],
            ['characterId' => 2, 'characterName' => 'Main', 'planets' => [$factoryPlanet]],
        ];
    }

    private function _planet(int $planetId, string $name, array $pins): array
    {
        return ['planet_id' => $planetId, 'name' => $name, 'type' => 'barren', 'pins' => $pins];
    }

    /**
     * @param list<array{0: int, 1: int}> $inputs
     * @param list<array{0: int, 1: int}> $outputs
     */
    private function _factory(string $pinId, int $cycleTime, array $inputs, array $outputs): array
    {
        $mapItems = function (array $items): array {
            $mapped = [];
            foreach ($items as [$typeId, $quantity]) {
                $mapped[] = ['type_id' => $typeId, 'quantity' => $quantity];
            }
            return $mapped;
        };

        return [
            'pin_id' => $pinId,
            'category' => 'factory',
            'factory_info' => ['cycle_time' => $cycleTime, 'inputs' => $mapItems($inputs), 'outputs' => $mapItems($outputs)],
        ];
    }
}
