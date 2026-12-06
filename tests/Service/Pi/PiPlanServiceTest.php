<?php

namespace App\Tests\Service\Pi;

use App\Service\Pi\PiLogisticsCalculator;
use App\Service\Pi\PiPlanService;
use App\Service\Pi\PiSdeCatalog;
use App\Service\SdeService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

class PiPlanServiceTest extends TestCase
{
    private const NOBLE_METALS = 2270;
    private const BASE_METALS = 2267;
    private const PRECIOUS_METALS = 2399;
    private const REACTIVE_METALS = 2398;
    private const MECHANICAL_PARTS = 3689;

    public function testNormalizeKeepsValidEntries(): void
    {
        $planets = $this->_createService()->normalizePlanets([[
            'id' => 'entry-1',
            'planetId' => 40430705,
            'planetName' => ' J162819 1 ',
            'planetType' => 'Barren',
            'solarSystemName' => 'J162819',
            'characterName' => 'Alt A',
            'lines' => [['typeId' => self::PRECIOUS_METALS, 'factories' => 4]],
        ]]);

        $this->assertSame([[
            'id' => 'entry-1',
            'planetId' => 40430705,
            'planetName' => 'J162819 1',
            'planetType' => 'barren',
            'solarSystemName' => 'J162819',
            'characterName' => 'Alt A',
            'lines' => [['typeId' => self::PRECIOUS_METALS, 'factories' => 4]],
        ]], $planets);
    }

    public function testNormalizeDropsInvalidLinesAndMergesDuplicates(): void
    {
        $planets = $this->_createService()->normalizePlanets([[
            'id' => '<script>',
            'planetId' => 'abc',
            'planetName' => '<b>Planet</b>',
            'planetType' => 'gas',
            'lines' => [
                ['typeId' => 34, 'factories' => 5],
                ['typeId' => self::PRECIOUS_METALS, 'factories' => 0],
                ['typeId' => self::PRECIOUS_METALS, 'factories' => 150],
                ['typeId' => self::PRECIOUS_METALS, 'factories' => 150],
                'junk',
            ],
        ], 'junk']);

        $this->assertCount(1, $planets);
        $this->assertSame('script', $planets[0]['id']);
        $this->assertNull($planets[0]['planetId']);
        $this->assertSame('Planet', $planets[0]['planetName']);
        $this->assertSame([['typeId' => self::PRECIOUS_METALS, 'factories' => 200]], $planets[0]['lines']);
    }

    public function testNormalizeRejectsNonArrayInput(): void
    {
        $this->assertSame([], $this->_createService()->normalizePlanets('nope'));
    }

    public function testEvaluateReportsRawMaterialsAndHauling(): void
    {
        $service = $this->_createService();
        $planets = $service->normalizePlanets([
            $this->_entry('extract', 'barren', 'Alt A', [[self::PRECIOUS_METALS, 2], [self::REACTIVE_METALS, 2]]),
            $this->_entry('factory', 'barren', 'Main', [[self::MECHANICAL_PARTS, 1]]),
        ]);

        $evaluation = $service->evaluate($planets);

        $extractCheck = $evaluation['planets']['extract'];
        $this->assertSame([], $extractCheck['warnings']);
        $this->assertSame(['Noble Metals', 'Base Metals'], array_column($extractCheck['rawMaterials'], 'name'));
        // 2 factories x 3000 per 30 minutes
        $this->assertEqualsWithDelta(12000.0, $extractCheck['rawMaterials'][0]['perHour'], 0.001);

        $this->assertCount(1, $evaluation['destinations']);
        $this->assertSame('Main', $evaluation['destinations'][0]['characterName']);
        $this->assertSame(['Precious Metals', 'Reactive Metals'], array_column($evaluation['destinations'][0]['deliveries'], 'name'));
    }

    public function testEvaluateWarnsAboutPlanetTypeRestrictions(): void
    {
        $service = $this->_createService();
        $planets = $service->normalizePlanets([
            $this->_entry('gas', 'gas', 'Alt A', [[self::PRECIOUS_METALS, 1], [self::MECHANICAL_PARTS, 1]]),
        ]);

        $check = $service->evaluate($planets)['planets']['gas'];

        $this->assertContains('Precious Metals kann auf diesem Planetentyp nicht hergestellt werden.', $check['warnings']);
        $this->assertContains('Noble Metals ist auf diesem Planetentyp nicht abbaubar.', $check['warnings']);
        $this->assertFalse($check['rawMaterials'][0]['available']);
        // Mechanical Parts runs on gas planets and has no raw inputs
        $this->assertNotContains('Mechanical Parts kann auf diesem Planetentyp nicht hergestellt werden.', $check['warnings']);
    }

    private function _entry(string $id, string $planetType, string $characterName, array $lines): array
    {
        $planetLines = [];
        foreach ($lines as [$typeId, $factories]) {
            $planetLines[] = ['typeId' => $typeId, 'factories' => $factories];
        }

        return ['id' => $id, 'planetName' => 'Planet ' . $id, 'planetType' => $planetType, 'characterName' => $characterName, 'lines' => $planetLines];
    }

    private function _createService(): PiPlanService
    {
        $sdeService = $this->createStub(SdeService::class);
        $sdeService->method('getPlanetaryCommodities')->willReturn([
            ['typeId' => self::NOBLE_METALS, 'name' => 'Noble Metals', 'tier' => 0, 'volume' => 0.005],
            ['typeId' => self::BASE_METALS, 'name' => 'Base Metals', 'tier' => 0, 'volume' => 0.005],
            ['typeId' => self::PRECIOUS_METALS, 'name' => 'Precious Metals', 'tier' => 1, 'volume' => 0.19],
            ['typeId' => self::REACTIVE_METALS, 'name' => 'Reactive Metals', 'tier' => 1, 'volume' => 0.19],
            ['typeId' => self::MECHANICAL_PARTS, 'name' => 'Mechanical Parts', 'tier' => 2, 'volume' => 0.75],
        ]);

        $catalog = $this->createStub(PiSdeCatalog::class);
        $catalog->method('getSchematics')->willReturn([
            self::PRECIOUS_METALS => $this->_schematic(self::PRECIOUS_METALS, 'Precious Metals', 1800, 20, [[self::NOBLE_METALS, 3000]], ['barren', 'plasma']),
            self::REACTIVE_METALS => $this->_schematic(self::REACTIVE_METALS, 'Reactive Metals', 1800, 20, [[self::BASE_METALS, 3000]], ['barren', 'gas']),
            self::MECHANICAL_PARTS => $this->_schematic(self::MECHANICAL_PARTS, 'Mechanical Parts', 3600, 5, [[self::PRECIOUS_METALS, 40], [self::REACTIVE_METALS, 40]], ['barren', 'gas']),
        ]);
        $catalog->method('getPlanetResources')->willReturn([
            'barren' => [self::NOBLE_METALS, self::BASE_METALS],
            'gas' => [self::BASE_METALS],
        ]);

        return new PiPlanService($this->createStub(EntityManagerInterface::class), $sdeService, $catalog, new PiLogisticsCalculator());
    }

    private function _schematic(int $outputTypeId, string $name, int $cycleTime, int $outputQuantity, array $inputs, array $planetTypes): array
    {
        $schematicInputs = [];
        foreach ($inputs as [$typeId, $quantity]) {
            $schematicInputs[] = ['typeId' => $typeId, 'quantity' => $quantity];
        }

        return [
            'schematicId' => $outputTypeId,
            'name' => $name,
            'cycleTime' => $cycleTime,
            'outputTypeId' => $outputTypeId,
            'outputQuantity' => $outputQuantity,
            'inputs' => $schematicInputs,
            'planetTypes' => $planetTypes,
        ];
    }
}
