<?php

namespace App\Tests\Service;

use App\Service\PerformanceYearAggregator;
use PHPUnit\Framework\TestCase;

class PerformanceYearAggregatorTest extends TestCase
{
    public function testLedgerIsAggregatedByMonthCategoryItemAndCharacter(): void
    {
        $ledger = [
            '2026-03-02' => ['details' => [
                $this->_buildDetail('Pilot A', 'gas', 'Fullerite-C320', 10, 1000.0),
                $this->_buildDetail('Pilot B', 'gas', 'Fullerite-C320', 5, 500.0),
            ]],
            '2026-03-15' => ['details' => [
                $this->_buildDetail('Pilot A', 'ship_losses', 'Verlust: Venture', 1, -300.0),
            ]],
            '2026-07-01' => ['details' => [
                $this->_buildDetail('Pilot B', 'blue_loot', 'Sleeper Data Library', 2, 2000.0),
                $this->_buildDetail('Manuelle Buchung', 'custom_category', 'PI-Verkauf', 1, 100.0),
            ]],
            '2025-12-31' => ['details' => [
                $this->_buildDetail('Pilot A', 'gas', 'Fullerite-C320', 1, 99999.0),
            ]],
        ];

        $report = (new PerformanceYearAggregator())->aggregate($ledger, 2026);

        $this->assertSame(3300.0, $report['total']);
        $this->assertSame(1500.0, $report['byCategory']['gas']);
        $this->assertSame(-300.0, $report['byCategory']['ship_losses']);
        $this->assertSame(100.0, $report['byCategory']['other']);
        $this->assertSame(1200.0, $report['months'][2]['total']);
        $this->assertSame(2100.0, $report['months'][6]['total']);
        $this->assertSame(3, $report['activeDays']);
        $this->assertSame(['date' => '2026-07-01', 'total' => 2100.0], $report['bestDay']);

        $this->assertSame('Sleeper Data Library', $report['topItems'][0]['typeName']);
        $this->assertSame(15.0, $report['topItems'][1]['quantity']);
        $this->assertSame('Pilot B', $report['characters'][0]['name']);
        $this->assertSame(2500.0, $report['characters'][0]['total']);
        $this->assertSame(700.0, $report['characters'][1]['total']);
    }

    public function testEmptyLedgerReturnsZeroedReport(): void
    {
        $report = (new PerformanceYearAggregator())->aggregate([], 2026);

        $this->assertSame(0.0, $report['total']);
        $this->assertCount(12, $report['months']);
        $this->assertNull($report['bestDay']);
        $this->assertSame([], $report['topItems']);
    }

    /**
     * @return array<string, mixed>
     */
    private function _buildDetail(string $character, string $category, string $typeName, int $quantity, float $totalValue): array
    {
        return [
            'character' => $character,
            'category' => $category,
            'typeName' => $typeName,
            'quantity' => $quantity,
            'price' => $quantity > 0 ? $totalValue / $quantity : 0.0,
            'totalValue' => $totalValue,
            'isWallet' => false,
            'typeId' => 0,
        ];
    }
}
