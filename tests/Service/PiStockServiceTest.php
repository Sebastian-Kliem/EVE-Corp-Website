<?php

namespace App\Tests\Service;

use App\Entity\EveCharacter;
use App\Entity\EveCharacterAsset;
use App\Entity\EveCorporationAsset;
use App\Entity\User;
use App\Repository\EveCharacterAssetRepository;
use App\Repository\EveCharacterRepository;
use App\Repository\EveCorporationAssetRepository;
use App\Service\LocationService;
use App\Service\OwnedStockService;
use App\Service\PiStockService;
use App\Service\SdeService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PiStockServiceTest extends TestCase
{
    private const AQUEOUS_LIQUIDS = 2268;
    private const BACTERIA = 2393;
    private const WATER = 3645;
    private const COOLANT = 9832;
    private const BROADCAST_NODE = 2867;
    private const TRITANIUM = 34;

    private const NPC_STATION_ID = 60003760;
    private const STRUCTURE_ID = 1035000000001;
    private const OTHER_STRUCTURE_ID = 1031000000002;

    public function testGroupsCommoditiesByTierAndSumsStock(): void
    {
        $service = $this->_createService([
            self::BACTERIA => [$this->_location(self::NPC_STATION_ID, 1000), $this->_location(self::NPC_STATION_ID, 500, 'Container')],
            self::WATER => [$this->_location(self::NPC_STATION_ID, 200)],
            self::COOLANT => [$this->_location(self::NPC_STATION_ID, 40)],
        ]);

        $tiers = $service->getStockOverview(new User())['tiers'];

        $this->assertSame([0, 1, 2, 3, 4], array_column($tiers, 'tier'));
        $this->assertSame([0, 1700, 40, 0, 0], array_column($tiers, 'total'));
        $this->assertSame(['Bacteria', 'Water'], array_column($tiers[1]['items'], 'name'));
        $this->assertSame(1500, $tiers[1]['items'][0]['total']);
        $this->assertSame([], $tiers[3]['items']);
        // Commodities without stock are listed with zero
        $this->assertSame(0, $tiers[0]['items'][0]['total']);
    }

    public function testLocationsAreReturnedWithoutInternalLocationId(): void
    {
        $service = $this->_createService([
            self::BACTERIA => [$this->_location(self::NPC_STATION_ID, 1000, 'Container')],
        ]);

        $location = $service->getStockOverview(new User())['tiers'][1]['items'][0]['locations'][0];

        $this->assertArrayNotHasKey('locationId', $location);
        $this->assertSame('Container', $location['path']);
        $this->assertSame(1000, $location['quantity']);
    }

    public function testRequestsOwnStockIncludingShipCargoWithoutSharedCorpHangars(): void
    {
        $user = new User();
        $ownedStockService = $this->createMock(OwnedStockService::class);
        $ownedStockService->expects($this->once())
            ->method('getOwnedStock')
            ->with($user, [self::AQUEOUS_LIQUIDS, self::BACTERIA, self::WATER, self::COOLANT, self::BROADCAST_NODE], false, false, true)
            ->willReturn([]);

        $service = new PiStockService($this->_createEntityManager(), $ownedStockService, $this->_createLocationService([]), $this->_createSdeService());
        $service->getStockOverview($user);
    }

    public function testIgnoresCustomsOfficeKnownAsCorpAsset(): void
    {
        $service = $this->_createService(
            [self::BACTERIA => [$this->_location(self::STRUCTURE_ID, 3000), $this->_location(self::NPC_STATION_ID, 100)]],
            [self::STRUCTURE_ID => 'Spieler-Struktur'],
            [self::STRUCTURE_ID => 2233]
        );

        $bacteria = $service->getStockOverview(new User())['tiers'][1]['items'][0];

        $this->assertSame(100, $bacteria['total']);
        $this->assertCount(1, $bacteria['locations']);
    }

    #[DataProvider('customsOfficeNameProvider')]
    public function testIgnoresCustomsOfficeByName(string $rawName): void
    {
        $service = $this->_createService(
            [self::BACTERIA => [$this->_location(self::STRUCTURE_ID, 3000)]],
            [self::STRUCTURE_ID => $rawName]
        );

        $this->assertSame(0, $service->getStockOverview(new User())['tiers'][1]['total']);
    }

    public static function customsOfficeNameProvider(): array
    {
        return [
            'english' => ['Customs Office (J162819 II)'],
            'mapped on pi page' => ['Custom-Office - Planet Barren - J162819 II'],
            'german' => ['Zollamt J162819 II'],
            'abbreviation' => ['POCO II'],
        ];
    }

    public function testUnresolvedStructureHoldingOnlyCommoditiesIsCustomsOffice(): void
    {
        $service = $this->_createService(
            [self::BACTERIA => [$this->_location(self::STRUCTURE_ID, 3000)]],
            [self::STRUCTURE_ID => 'Spieler-Struktur'],
            [],
            [self::STRUCTURE_ID => [self::BACTERIA, self::WATER]]
        );

        $this->assertSame(0, $service->getStockOverview(new User())['tiers'][1]['total']);
    }

    public function testUnresolvedStructureHoldingOtherItemsIsCounted(): void
    {
        $service = $this->_createService(
            [self::BACTERIA => [$this->_location(self::STRUCTURE_ID, 3000)]],
            [self::STRUCTURE_ID => 'Spieler-Struktur'],
            [],
            [self::STRUCTURE_ID => [self::BACTERIA, self::TRITANIUM]]
        );

        $this->assertSame(3000, $service->getStockOverview(new User())['tiers'][1]['total']);
    }

    public function testUnresolvedStructureWithoutCharacterAssetsIsCounted(): void
    {
        $service = $this->_createService(
            [self::BACTERIA => [$this->_location(self::STRUCTURE_ID, 3000)]],
            [self::STRUCTURE_ID => 'Spieler-Struktur']
        );

        $this->assertSame(3000, $service->getStockOverview(new User())['tiers'][1]['total']);
    }

    public function testResolvedStructureIsCounted(): void
    {
        $service = $this->_createService(
            [self::BACTERIA => [$this->_location(self::STRUCTURE_ID, 3000), $this->_location(self::OTHER_STRUCTURE_ID, 500)]],
            [self::STRUCTURE_ID => 'Forge of Ptah', self::OTHER_STRUCTURE_ID => 'Great Temple of Duat'],
            [],
            [self::STRUCTURE_ID => [self::BACTERIA], self::OTHER_STRUCTURE_ID => [self::BACTERIA]]
        );

        $this->assertSame(3500, $service->getStockOverview(new User())['tiers'][1]['total']);
    }

    public function testItemsInContainersAreAlwaysCounted(): void
    {
        // Customs offices cannot hold containers, so a container path rules them out
        $service = $this->_createService(
            [self::BACTERIA => [$this->_location(self::STRUCTURE_ID, 3000, 'Grundstoffe (Station Warehouse Container)')]],
            [self::STRUCTURE_ID => 'Custom-Office - Planet Barren - J162819 II'],
            [self::STRUCTURE_ID => 2233]
        );

        $this->assertSame(3000, $service->getStockOverview(new User())['tiers'][1]['total']);
    }

    public function testReturnsStockTargetsOfUser(): void
    {
        $user = (new User())->setPiStockTargets([2 => ['min' => 20000, 'max' => 60000]]);

        $targets = $this->_createService([])->getStockOverview($user)['targets'];

        $this->assertSame(['min' => 20000, 'max' => 60000], $targets[2]);
        $this->assertSame(['min' => 0, 'max' => 0], $targets[0]);
    }

    /**
     * @param array<int, list<array<string, mixed>>> $locationsByTypeId
     * @param array<int, string> $rawNamesByLocationId
     * @param array<int, int> $corpAssetTypeIdsByItemId
     * @param array<int, list<int>> $storedTypeIdsByLocationId
     */
    private function _createService(array $locationsByTypeId, array $rawNamesByLocationId = [], array $corpAssetTypeIdsByItemId = [], array $storedTypeIdsByLocationId = []): PiStockService
    {
        $ownedStock = [];
        foreach ($locationsByTypeId as $typeId => $locations) {
            $total = 0;
            foreach ($locations as $location) {
                $total += $location['quantity'];
            }
            $ownedStock[$typeId] = ['total' => $total, 'locations' => $locations];
        }

        $ownedStockService = $this->createStub(OwnedStockService::class);
        $ownedStockService->method('getOwnedStock')->willReturn($ownedStock);

        return new PiStockService(
            $this->_createEntityManager($corpAssetTypeIdsByItemId, $storedTypeIdsByLocationId),
            $ownedStockService,
            $this->_createLocationService($rawNamesByLocationId),
            $this->_createSdeService()
        );
    }

    /**
     * @param array<int, int> $corpAssetTypeIdsByItemId
     * @param array<int, list<int>> $storedTypeIdsByLocationId
     */
    private function _createEntityManager(array $corpAssetTypeIdsByItemId = [], array $storedTypeIdsByLocationId = []): EntityManagerInterface
    {
        $corpAssetRepository = $this->createStub(EveCorporationAssetRepository::class);
        $corpAssetRepository->method('findOneBy')->willReturnCallback(function (array $criteria) use ($corpAssetTypeIdsByItemId): ?EveCorporationAsset {
            $itemId = $criteria['itemId'];
            if (!isset($corpAssetTypeIdsByItemId[$itemId])) {
                return null;
            }
            return (new EveCorporationAsset())->setItemId($itemId)->setTypeId($corpAssetTypeIdsByItemId[$itemId]);
        });

        $characterRepository = $this->createStub(EveCharacterRepository::class);
        $characterRepository->method('findBy')->willReturn([new EveCharacter()]);

        $assetRepository = $this->createStub(EveCharacterAssetRepository::class);
        $assetRepository->method('findDistinctTypeIdsAtLocation')->willReturnCallback(
            fn(array $characters, int $locationId): array => $storedTypeIdsByLocationId[$locationId] ?? []
        );

        $repositories = [
            EveCorporationAsset::class => $corpAssetRepository,
            EveCharacter::class => $characterRepository,
            EveCharacterAsset::class => $assetRepository,
        ];

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturnCallback(fn(string $className) => $repositories[$className]);

        return $entityManager;
    }

    /**
     * @param array<int, string> $rawNamesByLocationId
     */
    private function _createLocationService(array $rawNamesByLocationId): LocationService
    {
        $locationService = $this->createStub(LocationService::class);
        $locationService->method('resolveLocation')->willReturnCallback(
            fn(int $locationId): array => ['name' => 'Location', 'systemName' => 'J162819', 'rawName' => $rawNamesByLocationId[$locationId] ?? 'Location']
        );

        return $locationService;
    }

    private function _createSdeService(): SdeService
    {
        $sdeService = $this->createStub(SdeService::class);
        $sdeService->method('getPlanetaryCommodities')->willReturn([
            ['typeId' => self::AQUEOUS_LIQUIDS, 'name' => 'Aqueous Liquids', 'tier' => 0],
            ['typeId' => self::BACTERIA, 'name' => 'Bacteria', 'tier' => 1],
            ['typeId' => self::WATER, 'name' => 'Water', 'tier' => 1],
            ['typeId' => self::COOLANT, 'name' => 'Coolant', 'tier' => 2],
            ['typeId' => self::BROADCAST_NODE, 'name' => 'Broadcast Node', 'tier' => 4],
        ]);

        return $sdeService;
    }

    /**
     * @return array{locationId: int, location: string, system: ?string, path: string, owner: string, quantity: int}
     */
    private function _location(int $locationId, int $quantity, string $path = ''): array
    {
        return [
            'locationId' => $locationId,
            'location' => 'J162819 - Location',
            'system' => 'J162819',
            'path' => $path,
            'owner' => 'Character',
            'quantity' => $quantity,
        ];
    }
}
