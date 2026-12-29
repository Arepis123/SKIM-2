<?php

namespace Tests\Unit;

use App\Support\SpreadsheetReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class SpreadsheetReaderTest extends TestCase
{
    /** @return array<int, list<string>> $contents read as a file with $extension */
    private function read(string $contents, string $extension): array
    {
        $path = tempnam(sys_get_temp_dir(), 'sheet');
        file_put_contents($path, $contents);

        try {
            return SpreadsheetReader::rows($path, $extension);
        } finally {
            unlink($path);
        }
    }

    /** @return array<string, array{string}> the same two rows, as Excel and others save them */
    public static function encodings(): array
    {
        $text = "Name,Place\nJosé,\"Cox’s Bazar\"\n";

        return [
            'UTF-8' => [$text],
            'Excel "CSV UTF-8"' => ["\xEF\xBB\xBF{$text}"],
            'Excel "CSV"' => [mb_convert_encoding($text, 'Windows-1252', 'UTF-8')],
            'UTF-16' => ["\xFF\xFE".mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')],
        ];
    }

    #[DataProvider('encodings')]
    public function test_a_csv_is_read_whatever_its_encoding(string $contents): void
    {
        $this->assertSame([['Name', 'Place'], ['José', 'Cox’s Bazar']], $this->read($contents, 'csv'));
    }

    public function test_an_excel_row_keeps_its_place_after_empty_rows_excel_left_out(): void
    {
        $cell = fn (string $at, string $value) => "<c r=\"{$at}\" t=\"inlineStr\"><is><t>{$value}</t></is></c>";
        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $path = tempnam(sys_get_temp_dir(), 'sheet');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', "<workbook xmlns=\"{$main}\" xmlns:r=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships\"><sheets><sheet name=\"Sheet1\" sheetId=\"1\" r:id=\"rId1\"/></sheets></workbook>");
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', "<worksheet xmlns=\"{$main}\"><sheetData><row r=\"1\">{$cell('A1', 'Name')}{$cell('C1', 'Trade')}</row><row r=\"5\">{$cell('A5', 'Budi')}</row><row>{$cell('A6', 'Agus')}</row></sheetData></worksheet>");
        $zip->close();
        $contents = file_get_contents($path);
        unlink($path);

        $this->assertSame([0 => ['Name', '', 'Trade'], 4 => ['Budi'], 5 => ['Agus']], $this->read($contents, 'xlsx'));
    }
}
