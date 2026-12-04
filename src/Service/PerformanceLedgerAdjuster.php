<?php

namespace App\Service;

use App\Entity\PerformanceExclusion;
use App\Entity\PerformanceManualEntry;

/**
 * Applies user exclusions and manual entries to a precalculated base ledger.
 */
class PerformanceLedgerAdjuster
{
    private const MINING_CATEGORIES = ['ore_ice', 'gas'];
    private const SUMMARY_CATEGORIES = ['gas', 'ore_ice', 'blue_loot', 'abyss_loot', 'hacking_salvage', 'wallet_rewards', 'ship_losses', 'other'];

    /**
     * @param array<string, array> $baseLedger [date] => day data, as returned by PerformanceEngine::calculateBaseLedger()
     * @param PerformanceExclusion[] $exclusions
     * @param PerformanceManualEntry[] $manualEntries
     * @return array<string, array> adjusted ledger, sorted descending by date
     */
    public function apply(array $baseLedger, string $rangeStart, array $exclusions, array $manualEntries): array
    {
        $exclusionMap = $this->_buildExclusionMap($exclusions);

        $adjustedLedger = [];
        foreach ($baseLedger as $dateStr => $dayData) {
            $adjustedLedger[$dateStr] = $this->_removeExcludedDetails($dayData, $exclusionMap);
        }

        foreach ($manualEntries as $entry) {
            $dateStr = $entry->getDate()->format('Y-m-d');
            if ($dateStr < $rangeStart) {
                continue;
            }
            if (!isset($adjustedLedger[$dateStr])) {
                $adjustedLedger[$dateStr] = $this->_createEmptyDay($dateStr);
            }
            $adjustedLedger[$dateStr] = $this->_addManualEntry($adjustedLedger[$dateStr], $entry);
        }

        $result = [];
        foreach ($adjustedLedger as $dateStr => $dayData) {
            if (empty($dayData['details'])) {
                continue;
            }
            usort($dayData['details'], fn($a, $b) => $b['totalValue'] <=> $a['totalValue']);
            $dayData['summary'] = $this->_buildSummary($dayData['details']);
            $result[$dateStr] = $dayData;
        }

        krsort($result);
        return $result;
    }

    /**
     * @param PerformanceExclusion[] $exclusions
     * @return array<string, true>
     */
    private function _buildExclusionMap(array $exclusions): array
    {
        $exclusionMap = [];
        foreach ($exclusions as $exclusion) {
            $key = $this->_buildKey(
                $exclusion->getDate()->format('Y-m-d'),
                (string)$exclusion->getCategory(),
                (string)$exclusion->getTypeName(),
                (string)$exclusion->getCharacterName()
            );
            $exclusionMap[$key] = true;
        }

        return $exclusionMap;
    }

    private function _removeExcludedDetails(array $dayData, array $exclusionMap): array
    {
        $keptDetails = [];
        foreach ($dayData['details'] as $detail) {
            if ($this->_isExcluded($dayData['date'], $detail, $exclusionMap)) {
                continue;
            }
            $keptDetails[] = $detail;
        }
        $dayData['details'] = $keptDetails;

        return $dayData;
    }

    private function _isExcluded(string $dateStr, array $detail, array $exclusionMap): bool
    {
        $key = $this->_buildKey($dateStr, $detail['category'], $detail['typeName'], $detail['character']);
        if (isset($exclusionMap[$key])) {
            return true;
        }

        // Older mining exclusions were stored with the raw (uncompressed) name
        if (in_array($detail['category'], self::MINING_CATEGORIES, true)) {
            $legacyName = (string)preg_replace('/^Compressed /', '', $detail['typeName']);
            $legacyKey = $this->_buildKey($dateStr, $detail['category'], $legacyName, $detail['character']);
            return isset($exclusionMap[$legacyKey]);
        }

        return false;
    }

    private function _addManualEntry(array $dayData, PerformanceManualEntry $entry): array
    {
        $amount = (float)$entry->getAmount();
        $category = (string)$entry->getCategory();
        $characterName = $entry->getCharacter() ? $entry->getCharacter()->getName() : 'Manuelle Buchung';

        $dayData['details'][] = [
            'character' => $characterName,
            'category' => $category,
            'typeName' => $entry->getDescription(),
            'quantity' => 1,
            'price' => $amount,
            'totalValue' => $amount,
            'isWallet' => false,
            'typeId' => 0,
            'manualEntryId' => $entry->getId(),
        ];

        return $dayData;
    }

    private function _createEmptyDay(string $dateStr): array
    {
        return [
            'date' => $dateStr,
            'summary' => [],
            'details' => [],
        ];
    }

    private function _buildSummary(array $details): array
    {
        $byCategory = [];
        foreach (self::SUMMARY_CATEGORIES as $category) {
            $byCategory[$category] = 0.0;
        }

        $totalValue = 0.0;
        foreach ($details as $detail) {
            // Unknown categories (e.g. from manual entries) are summed up as "other"
            $category = isset($byCategory[$detail['category']]) ? $detail['category'] : 'other';
            $byCategory[$category] += $detail['totalValue'];
            $totalValue += $detail['totalValue'];
        }

        return ['totalValue' => $totalValue, 'byCategory' => $byCategory];
    }

    private function _buildKey(string $dateStr, string $category, string $typeName, string $characterName): string
    {
        return sprintf('%s_%s_%s_%s', $dateStr, $category, $typeName, $characterName);
    }
}
