<?php

namespace App\Service;

/**
 * Aggregates an adjusted ledger into a yearly earnings report (months, categories, items, characters).
 * Works on any ledger, so ledgers of several users can be merged for a corp report.
 */
class PerformanceYearAggregator
{
    public const CATEGORIES = ['gas', 'ore_ice', 'blue_loot', 'abyss_loot', 'hacking_salvage', 'wallet_rewards', 'ship_losses', 'other'];
    private const TOP_ITEM_LIMIT = 30;

    /**
     * @param array<string, array{details: array<int, array<string, mixed>>}> $ledger [Y-m-d] => day data
     * @return array<string, mixed>
     */
    public function aggregate(array $ledger, int $year): array
    {
        $months = [];
        for ($month = 1; $month <= 12; $month++) {
            $months[] = ['month' => $month, 'total' => 0.0, 'byCategory' => $this->_emptyCategories()];
        }

        $totals = $this->_emptyCategories();
        $items = [];
        $characters = [];
        $bestDay = null;
        $activeDays = 0;

        foreach ($ledger as $dateStr => $dayData) {
            if ((int)substr((string)$dateStr, 0, 4) !== $year || empty($dayData['details'])) {
                continue;
            }
            $activeDays++;
            $monthIndex = (int)substr((string)$dateStr, 5, 2) - 1;
            $dayTotal = 0.0;

            foreach ($dayData['details'] as $detail) {
                $category = in_array($detail['category'], self::CATEGORIES, true) ? $detail['category'] : 'other';
                $value = (float)$detail['totalValue'];
                $dayTotal += $value;

                $months[$monthIndex]['byCategory'][$category] += $value;
                $months[$monthIndex]['total'] += $value;
                $totals[$category] += $value;

                $this->_addItem($items, $detail, $category, $value);
                $this->_addCharacter($characters, (string)$detail['character'], $category, $value);
            }

            if ($bestDay === null || $dayTotal > $bestDay['total']) {
                $bestDay = ['date' => (string)$dateStr, 'total' => $dayTotal];
            }
        }

        return [
            'year' => $year,
            'total' => array_sum($totals),
            'byCategory' => $totals,
            'months' => $months,
            'topItems' => $this->_sortAndLimit($items, self::TOP_ITEM_LIMIT),
            'characters' => $this->_sortAndLimit($characters, null),
            'bestDay' => $bestDay,
            'activeDays' => $activeDays,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $items
     * @param array<string, mixed> $detail
     */
    private function _addItem(array &$items, array $detail, string $category, float $value): void
    {
        $key = $category . '|' . $detail['typeName'];
        if (!isset($items[$key])) {
            $items[$key] = [
                'typeId' => (int)($detail['typeId'] ?? 0),
                'typeName' => (string)$detail['typeName'],
                'category' => $category,
                'quantity' => 0.0,
                'total' => 0.0,
            ];
        }
        $items[$key]['quantity'] += (float)$detail['quantity'];
        $items[$key]['total'] += $value;
    }

    /**
     * @param array<string, array<string, mixed>> $characters
     */
    private function _addCharacter(array &$characters, string $characterName, string $category, float $value): void
    {
        if (!isset($characters[$characterName])) {
            $characters[$characterName] = ['name' => $characterName, 'total' => 0.0, 'byCategory' => $this->_emptyCategories()];
        }
        $characters[$characterName]['byCategory'][$category] += $value;
        $characters[$characterName]['total'] += $value;
    }

    /**
     * @param array<string, array<string, mixed>> $rows
     * @return list<array<string, mixed>> sorted by total descending
     */
    private function _sortAndLimit(array $rows, ?int $limit): array
    {
        $list = array_values($rows);
        usort($list, fn($left, $right) => $right['total'] <=> $left['total']);

        return $limit === null ? $list : array_slice($list, 0, $limit);
    }

    /**
     * @return array<string, float>
     */
    private function _emptyCategories(): array
    {
        return array_fill_keys(self::CATEGORIES, 0.0);
    }
}
