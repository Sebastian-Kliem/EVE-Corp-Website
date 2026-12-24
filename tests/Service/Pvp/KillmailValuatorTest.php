<?php

namespace App\Tests\Service\Pvp;

use App\Entity\EveKillmail;
use App\Service\JitaPriceService;
use App\Service\Pvp\KillmailValuator;
use PHPUnit\Framework\TestCase;

class KillmailValuatorTest extends TestCase
{
    public function testHullItemsAndNestedContentAreValued(): void
    {
        $killmail = $this->_buildKillmail([
            ['item_type_id' => 2, 'flag' => 27, 'quantity_destroyed' => 2, 'singleton' => 0],
            ['item_type_id' => 3, 'flag' => 5, 'quantity_dropped' => 10, 'singleton' => 0],
            [
                'item_type_id' => 4, 'flag' => 5, 'quantity_destroyed' => 1, 'singleton' => 0,
                'items' => [['item_type_id' => 3, 'flag' => 5, 'quantity_destroyed' => 5, 'singleton' => 0]],
            ],
        ]);

        $valuator = new KillmailValuator($this->_createPriceService([1 => 1000.0, 2 => 100.0, 3 => 1.0, 4 => 50.0]));

        $this->assertTrue($valuator->valuate($killmail));
        // Hull 1000 + 2x100 + 10x1 + container 50 + nested 5x1
        $this->assertSame(1265.0, $killmail->getTotalValue());
        $this->assertSame([1 => 1000.0, 2 => 100.0, 3 => 1.0, 4 => 50.0], $killmail->getItemPrices());
    }

    public function testBlueprintCopiesHaveNoValue(): void
    {
        $killmail = $this->_buildKillmail([
            ['item_type_id' => 5, 'flag' => 5, 'quantity_destroyed' => 1, 'singleton' => 2],
        ]);

        $valuator = new KillmailValuator($this->_createPriceService([1 => 1000.0, 5 => 500000.0]));
        $valuator->valuate($killmail);

        $this->assertSame(1000.0, $killmail->getTotalValue());
    }

    public function testMissingPricesLeaveKillmailUnvalued(): void
    {
        $killmail = $this->_buildKillmail([]);

        $valuator = new KillmailValuator($this->_createPriceService([]));

        $this->assertFalse($valuator->valuate($killmail));
        $this->assertNull($killmail->getTotalValue());
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private function _buildKillmail(array $items): EveKillmail
    {
        $killmail = new EveKillmail();
        $killmail->setVictimShipTypeId(1);
        $killmail->setData(['victim' => ['ship_type_id' => 1, 'items' => $items]]);

        return $killmail;
    }

    /**
     * @param array<int, float> $prices
     */
    private function _createPriceService(array $prices): JitaPriceService
    {
        $priceService = $this->createStub(JitaPriceService::class);
        $priceService->method('getGlobalPrices')->willReturn($prices);

        return $priceService;
    }
}
