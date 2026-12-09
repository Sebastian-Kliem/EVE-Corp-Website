<?php

namespace App\Tests\Service\StationFee;

use App\Service\StationFee\StationFeeSpreadsheetReader;
use PHPUnit\Framework\TestCase;

class StationFeeSpreadsheetReaderTest extends TestCase
{
    private string $filePath;

    protected function setUp(): void
    {
        $this->filePath = sys_get_temp_dir() . '/station-fee-' . uniqid() . '.xlsx';
    }

    protected function tearDown(): void
    {
        if (is_file($this->filePath)) {
            unlink($this->filePath);
        }
    }

    public function testReadsRatesPaymentsAndInactiveMarker(): void
    {
        $this->_writeWorkbook([
            1 => ['A' => 'Kosten'],
            3 => ['C' => 'Erstmal Abgemeldet'],
            4 => ['A' => 'Monat', 'B' => 'Beitrag Soll', 'C' => 'Yolo', 'D' => 'Bob'],
            5 => ['A' => 'Januar', 'B' => 200000000, 'C' => 200000000, 'D' => 600000000],
            6 => ['A' => 'Februar', 'B' => 200000000, 'C' => 200000000],
            7 => ['A' => 'März', 'B' => 200000000],
            8 => ['A' => 'Guthaben', 'C' => 0],
        ]);

        $result = (new StationFeeSpreadsheetReader())->read($this->filePath, 2026);

        $this->assertSame(['2026-01' => 200000000, '2026-02' => 200000000, '2026-03' => 200000000], $result['rates']);
        $this->assertSame([
            ['name' => 'Yolo', 'inactive' => true, 'payments' => ['2026-01' => 200000000, '2026-02' => 200000000]],
            ['name' => 'Bob', 'inactive' => false, 'payments' => ['2026-01' => 600000000]],
        ], $result['members']);
    }

    public function testMissingSheetFails(): void
    {
        $this->_writeWorkbook([1 => ['A' => 'Monat']]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Tabellenblatt "Zahlungen" nicht gefunden.');

        (new StationFeeSpreadsheetReader())->read($this->filePath, 2026, 'Zahlungen');
    }

    public function testMissingHeaderFails(): void
    {
        $this->_writeWorkbook([1 => ['A' => 'Kosten']]);

        $this->expectException(\RuntimeException::class);

        (new StationFeeSpreadsheetReader())->read($this->filePath, 2026);
    }

    /**
     * Minimal xlsx with one sheet "Betrieb"; strings go to sharedStrings, numbers stay inline.
     *
     * @param array<int, array<string, string|int>> $rows
     */
    private function _writeWorkbook(array $rows): void
    {
        $sharedStrings = [];
        $rowXml = '';
        foreach ($rows as $rowNumber => $cells) {
            $cellXml = '';
            foreach ($cells as $column => $value) {
                if (is_int($value)) {
                    $cellXml .= sprintf('<c r="%s%d"><v>%d</v></c>', $column, $rowNumber, $value);
                    continue;
                }
                $sharedStrings[] = $value;
                $cellXml .= sprintf('<c r="%s%d" t="s"><v>%d</v></c>', $column, $rowNumber, count($sharedStrings) - 1);
            }
            $rowXml .= sprintf('<row r="%d">%s</row>', $rowNumber, $cellXml);
        }

        $stringItems = '';
        foreach ($sharedStrings as $string) {
            $stringItems .= '<si><t>' . htmlspecialchars($string) . '</t></si>';
        }

        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $archive = new \ZipArchive();
        $archive->open($this->filePath, \ZipArchive::CREATE);
        $archive->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="' . $main . '" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Betrieb" sheetId="1" r:id="rId3"/></sheets></workbook>');
        $archive->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId3" Type="worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $archive->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="' . $main . '">' . $stringItems . '</sst>');
        $archive->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0"?><worksheet xmlns="' . $main . '"><sheetData>' . $rowXml . '</sheetData></worksheet>');
        $archive->close();
    }
}
