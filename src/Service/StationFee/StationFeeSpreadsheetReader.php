<?php

namespace App\Service\StationFee;

/**
 * Reads the payment table of the former station fee spreadsheet (xlsx) without an external library.
 *
 * Expected layout: a header row "Monat | Beitrag Soll | <member> ...", followed by one row per month
 * (German month names) with the target fee and the payments per member. A marker containing
 * "abgemeldet" above a member column flags the member as inactive.
 */
class StationFeeSpreadsheetReader
{
    private const NAMESPACE_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const NAMESPACE_RELATIONSHIPS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const NAMESPACE_PACKAGE_RELATIONSHIPS = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private const MONTHS = [
        'januar' => 1, 'februar' => 2, 'märz' => 3, 'maerz' => 3, 'april' => 4, 'mai' => 5, 'juni' => 6,
        'juli' => 7, 'august' => 8, 'september' => 9, 'oktober' => 10, 'november' => 11, 'dezember' => 12,
    ];

    /**
     * @return array{rates: array<string, int>, members: list<array{name: string, inactive: bool, payments: array<string, int>}>}
     *         months as "YYYY-MM"
     */
    public function read(string $path, int $year, string $sheetName = 'Betrieb'): array
    {
        $rows = $this->_readSheetRows($path, $sheetName);

        $headerRowNumber = $this->_findHeaderRow($rows);
        if ($headerRowNumber === null) {
            throw new \RuntimeException('Kopfzeile "Monat | Beitrag Soll" nicht gefunden.');
        }

        $memberColumns = [];
        foreach ($rows[$headerRowNumber] as $column => $value) {
            if ($column !== 'A' && $column !== 'B' && trim((string) $value) !== '') {
                $memberColumns[$column] = trim((string) $value);
            }
        }

        $markerRow = $rows[$headerRowNumber - 1] ?? [];
        $members = [];
        foreach ($memberColumns as $column => $name) {
            $members[$column] = [
                'name' => $name,
                'inactive' => str_contains(mb_strtolower((string) ($markerRow[$column] ?? '')), 'abgemeldet'),
                'payments' => [],
            ];
        }

        $rates = [];
        foreach ($rows as $rowNumber => $row) {
            if ($rowNumber <= $headerRowNumber) {
                continue;
            }
            $monthNumber = self::MONTHS[mb_strtolower(trim((string) ($row['A'] ?? '')))] ?? null;
            if ($monthNumber === null) {
                break;
            }
            $monthKey = sprintf('%04d-%02d', $year, $monthNumber);
            if (is_numeric($row['B'] ?? null)) {
                $rates[$monthKey] = (int) round((float) $row['B']);
            }
            foreach ($memberColumns as $column => $name) {
                if (is_numeric($row[$column] ?? null) && (float) $row[$column] != 0) {
                    $members[$column]['payments'][$monthKey] = (int) round((float) $row[$column]);
                }
            }
        }

        return ['rates' => $rates, 'members' => array_values($members)];
    }

    /**
     * @param array<int, array<string, string>> $rows
     */
    private function _findHeaderRow(array $rows): ?int
    {
        foreach ($rows as $rowNumber => $row) {
            if (trim((string) ($row['A'] ?? '')) === 'Monat' && trim((string) ($row['B'] ?? '')) === 'Beitrag Soll') {
                return $rowNumber;
            }
        }

        return null;
    }

    /**
     * Cell values of a sheet, indexed by row number and column letter.
     *
     * @return array<int, array<string, string>>
     */
    private function _readSheetRows(string $path, string $sheetName): array
    {
        if (!is_file($path)) {
            throw new \RuntimeException(sprintf('Datei "%s" nicht gefunden.', $path));
        }

        $archive = new \ZipArchive();
        if ($archive->open($path) !== true) {
            throw new \RuntimeException(sprintf('Datei "%s" ist keine gültige xlsx-Datei.', $path));
        }

        try {
            $sharedStrings = $this->_readSharedStrings($archive);
            $sheetXml = $this->_loadXml($archive, $this->_findSheetPath($archive, $sheetName));
        } finally {
            $archive->close();
        }

        $rows = [];
        $sheetXml->registerXPathNamespace('main', self::NAMESPACE_MAIN);
        foreach ($sheetXml->xpath('//main:sheetData/main:row/main:c') ?: [] as $cell) {
            if (!preg_match('/^([A-Z]+)(\d+)$/', (string) $cell->attributes()['r'], $matches)) {
                continue;
            }
            $value = $this->_readCellValue($cell, $sharedStrings);
            if ($value !== null) {
                $rows[(int) $matches[2]][$matches[1]] = $value;
            }
        }
        ksort($rows);

        return $rows;
    }

    /**
     * @param list<string> $sharedStrings
     */
    private function _readCellValue(\SimpleXMLElement $cell, array $sharedStrings): ?string
    {
        $children = $cell->children(self::NAMESPACE_MAIN);
        $type = (string) $cell->attributes()['t'];

        if ($type === 'inlineStr') {
            return $this->_collectText($children->is);
        }
        if (!isset($children->v)) {
            return null;
        }

        $rawValue = (string) $children->v;

        return $type === 's' ? ($sharedStrings[(int) $rawValue] ?? '') : $rawValue;
    }

    /**
     * @return list<string>
     */
    private function _readSharedStrings(\ZipArchive $archive): array
    {
        if ($archive->locateName('xl/sharedStrings.xml') === false) {
            return [];
        }

        $strings = [];
        foreach ($this->_loadXml($archive, 'xl/sharedStrings.xml')->children(self::NAMESPACE_MAIN)->si as $stringItem) {
            $strings[] = $this->_collectText($stringItem);
        }

        return $strings;
    }

    /**
     * Concatenates all text runs of a string item (rich text is split into several runs).
     */
    private function _collectText(\SimpleXMLElement $element): string
    {
        $element->registerXPathNamespace('main', self::NAMESPACE_MAIN);
        $text = '';
        foreach ($element->xpath('.//main:t') ?: [] as $textNode) {
            $text .= (string) $textNode;
        }

        return $text;
    }

    private function _findSheetPath(\ZipArchive $archive, string $sheetName): string
    {
        $workbook = $this->_loadXml($archive, 'xl/workbook.xml');
        $relationshipId = null;
        foreach ($workbook->children(self::NAMESPACE_MAIN)->sheets->sheet as $sheet) {
            if ((string) $sheet->attributes()['name'] === $sheetName) {
                $relationshipId = (string) $sheet->attributes(self::NAMESPACE_RELATIONSHIPS)['id'];
                break;
            }
        }
        if ($relationshipId === null) {
            throw new \RuntimeException(sprintf('Tabellenblatt "%s" nicht gefunden.', $sheetName));
        }

        $relationships = $this->_loadXml($archive, 'xl/_rels/workbook.xml.rels');
        foreach ($relationships->children(self::NAMESPACE_PACKAGE_RELATIONSHIPS)->Relationship as $relationship) {
            if ((string) $relationship->attributes()['Id'] === $relationshipId) {
                $target = ltrim((string) $relationship->attributes()['Target'], '/');

                return str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
            }
        }

        throw new \RuntimeException(sprintf('Tabellenblatt "%s" ist in der Datei nicht verknüpft.', $sheetName));
    }

    private function _loadXml(\ZipArchive $archive, string $entryName): \SimpleXMLElement
    {
        $content = $archive->getFromName($entryName);
        $xml = $content !== false ? simplexml_load_string($content) : false;
        if ($xml === false) {
            throw new \RuntimeException(sprintf('"%s" konnte nicht gelesen werden.', $entryName));
        }

        return $xml;
    }
}
