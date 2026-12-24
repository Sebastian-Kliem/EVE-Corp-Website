<?php

namespace App\Service\Pvp;

use App\Entity\EveKillmail;
use App\Service\JitaPriceService;

/**
 * Values a killmail (hull plus destroyed and dropped items) with the current ESI average prices and stores the result on the entity.
 */
class KillmailValuator
{
    // Blueprint copies are flagged with singleton 2 and have no market value
    private const SINGLETON_BLUEPRINT_COPY = 2;

    public function __construct(
        private readonly JitaPriceService $jitaPriceService
    ) {}

    /**
     * @return bool false if no prices were available, the killmail then stays unvalued
     */
    public function valuate(EveKillmail $killmail): bool
    {
        $globalPrices = $this->jitaPriceService->getGlobalPrices();
        if (empty($globalPrices)) {
            return false;
        }

        $itemPrices = [];
        $totalValue = 0.0;

        $shipTypeId = $killmail->getVictimShipTypeId();
        if ($shipTypeId !== null) {
            $shipPrice = $globalPrices[$shipTypeId] ?? 0.0;
            $itemPrices[$shipTypeId] = $shipPrice;
            $totalValue += $shipPrice;
        }

        $victimItems = $killmail->getData()['victim']['items'] ?? [];
        if (is_array($victimItems)) {
            $totalValue += $this->_sumItems($victimItems, $globalPrices, $itemPrices);
        }

        $killmail->setTotalValue($totalValue);
        $killmail->setItemPrices($itemPrices);

        return true;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @param array<int, float> $globalPrices
     * @param array<int, float> $itemPrices collects the unit price per type
     */
    private function _sumItems(array $items, array $globalPrices, array &$itemPrices): float
    {
        $sum = 0.0;
        foreach ($items as $item) {
            if (!isset($item['item_type_id'])) {
                continue;
            }

            $typeId = (int)$item['item_type_id'];
            $isBlueprintCopy = (int)($item['singleton'] ?? 0) === self::SINGLETON_BLUEPRINT_COPY;
            $unitPrice = $isBlueprintCopy ? 0.0 : ($globalPrices[$typeId] ?? 0.0);
            if (!$isBlueprintCopy) {
                $itemPrices[$typeId] = $unitPrice;
            }

            $quantity = (int)($item['quantity_destroyed'] ?? 0) + (int)($item['quantity_dropped'] ?? 0);
            $sum += $quantity * $unitPrice;

            // Containers carry their content as nested items
            if (isset($item['items']) && is_array($item['items'])) {
                $sum += $this->_sumItems($item['items'], $globalPrices, $itemPrices);
            }
        }

        return $sum;
    }
}
