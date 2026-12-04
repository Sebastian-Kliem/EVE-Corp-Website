<?php

namespace App\Tests\Service;

use App\Entity\PerformanceExclusion;
use App\Entity\PerformanceManualEntry;
use App\Service\PerformanceLedgerAdjuster;
use PHPUnit\Framework\TestCase;

class PerformanceLedgerAdjusterTest extends TestCase
{
    private PerformanceLedgerAdjuster $adjuster;

    protected function setUp(): void
    {
        $this->adjuster = new PerformanceLedgerAdjuster();
    }

    public function testExclusionRemovesDetailAndUpdatesSummary(): void
    {
        $baseLedger = [
            '2026-12-01' => $this->_buildDay('2026-12-01', [
                $this->_buildDetail('Pilot A', 'blue_loot', 'Sleeper Data Library', 1000.0),
                $this->_buildDetail('Pilot A', 'wallet_rewards', 'Kopfgeld-Auszahlung (Bounty)', 500.0),
            ]),
        ];
        $exclusions = [$this->_buildExclusion('2026-12-01', 'blue_loot', 'Sleeper Data Library', 'Pilot A')];

        $result = $this->adjuster->apply($baseLedger, '2026-09-01', $exclusions, []);

        $this->assertCount(1, $result['2026-12-01']['details']);
        $this->assertSame(500.0, $result['2026-12-01']['summary']['totalValue']);
        $this->assertSame(0.0, $result['2026-12-01']['summary']['byCategory']['blue_loot']);
        $this->assertSame(500.0, $result['2026-12-01']['summary']['byCategory']['wallet_rewards']);
    }

    public function testDayWithoutRemainingDetailsIsDropped(): void
    {
        $baseLedger = [
            '2026-12-01' => $this->_buildDay('2026-12-01', [
                $this->_buildDetail('Pilot A', 'ship_losses', 'Verlust: Rifter', -100.0),
            ]),
        ];
        $exclusions = [$this->_buildExclusion('2026-12-01', 'ship_losses', 'Verlust: Rifter', 'Pilot A')];

        $this->assertSame([], $this->adjuster->apply($baseLedger, '2026-09-01', $exclusions, []));
    }

    public function testLegacyMiningExclusionMatchesCompressedName(): void
    {
        $baseLedger = [
            '2026-12-01' => $this->_buildDay('2026-12-01', [
                $this->_buildDetail('Pilot A', 'ore_ice', 'Compressed Veldspar', 100.0),
            ]),
        ];
        $exclusions = [$this->_buildExclusion('2026-12-01', 'ore_ice', 'Veldspar', 'Pilot A')];

        $this->assertSame([], $this->adjuster->apply($baseLedger, '2026-09-01', $exclusions, []));
    }

    public function testManualEntriesAreAddedAndOutOfRangeEntriesIgnored(): void
    {
        $baseLedger = [
            '2026-12-01' => $this->_buildDay('2026-12-01', [
                $this->_buildDetail('Pilot A', 'blue_loot', 'Sleeper Data Library', 1000.0),
            ]),
        ];
        $manualEntries = [
            $this->_buildManualEntry('2026-12-02', 'custom_category', 'PI-Verkauf', '250'),
            $this->_buildManualEntry('2026-12-01', 'blue_loot', 'Nachtrag', '2000'),
            $this->_buildManualEntry('2026-08-01', 'other', 'Zu alt', '999'),
        ];

        $result = $this->adjuster->apply($baseLedger, '2026-09-01', [], $manualEntries);

        $this->assertSame(['2026-12-02', '2026-12-01'], array_keys($result));
        $this->assertSame(250.0, $result['2026-12-02']['summary']['byCategory']['other']);
        $this->assertSame('Nachtrag', $result['2026-12-01']['details'][0]['typeName']);
        $this->assertSame(3000.0, $result['2026-12-01']['summary']['byCategory']['blue_loot']);
        $this->assertSame('Manuelle Buchung', $result['2026-12-02']['details'][0]['character']);
    }

    private function _buildDay(string $date, array $details): array
    {
        return ['date' => $date, 'summary' => ['totalValue' => 0.0, 'byCategory' => []], 'details' => $details];
    }

    private function _buildDetail(string $character, string $category, string $typeName, float $totalValue): array
    {
        return [
            'character' => $character,
            'category' => $category,
            'typeName' => $typeName,
            'quantity' => 1,
            'price' => $totalValue,
            'totalValue' => $totalValue,
            'isWallet' => $category === 'wallet_rewards',
            'typeId' => 0,
        ];
    }

    private function _buildExclusion(string $date, string $category, string $typeName, string $characterName): PerformanceExclusion
    {
        return (new PerformanceExclusion())
            ->setDate(new \DateTimeImmutable($date))
            ->setCategory($category)
            ->setTypeName($typeName)
            ->setCharacterName($characterName)
            ->setAmount('0');
    }

    private function _buildManualEntry(string $date, string $category, string $description, string $amount): PerformanceManualEntry
    {
        return (new PerformanceManualEntry())
            ->setDate(new \DateTimeImmutable($date))
            ->setCategory($category)
            ->setDescription($description)
            ->setAmount($amount);
    }
}
