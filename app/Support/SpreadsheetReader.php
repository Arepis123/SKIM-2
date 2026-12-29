<?php

namespace App\Support;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Reads the first sheet of a CSV or Excel (.xlsx) file into rows of strings.
 * Small on purpose: no formulas, styles or dates beyond what the cell text holds.
 */
class SpreadsheetReader
{
    /** @return array<int, list<string>> each row by its place in the file, from 0: Excel leaves empty ones out */
    public static function rows(string $path, string $extension): array
    {
        return match (strtolower($extension)) {
            'csv', 'txt' => self::csv($path),
            'xlsx' => self::xlsx($path),
            default => throw new RuntimeException('Only CSV and Excel (.xlsx) files can be read.'),
        };
    }

    private static function csv(string $path): array
    {
        $rows = [];
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, self::utf8((string) file_get_contents($path)));
        rewind($handle);

        while (($row = fgetcsv($handle, escape: '')) !== false) {
            $rows[] = array_map(fn ($v) => trim((string) $v), $row);
        }
        fclose($handle);

        return $rows;
    }

    /** $text as UTF-8, without a byte-order mark. Excel's plain "CSV" is in Windows-1252, its "CSV UTF-8" starts with a mark. */
    private static function utf8(string $text): string
    {
        return match (true) {
            str_starts_with($text, "\xEF\xBB\xBF") => substr($text, 3),
            str_starts_with($text, "\xFF\xFE") => mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16LE'),
            str_starts_with($text, "\xFE\xFF") => mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16BE'),
            mb_check_encoding($text, 'UTF-8') => $text,
            default => mb_convert_encoding($text, 'UTF-8', 'Windows-1252'),
        };
    }

    private static function xlsx(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException('The Excel file could not be opened.');
        }

        $shared = [];
        if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
            foreach (self::xml($xml)->si as $si) {
                // Plain text, or rich text split into runs.
                $shared[] = isset($si->t) ? (string) $si->t : implode('', array_map('strval', $si->xpath('.//*[local-name()="t"]')));
            }
        }

        $sheet = $zip->getFromName(self::firstSheet($zip));
        $zip->close();
        if ($sheet === false) {
            throw new RuntimeException('The Excel file has no worksheet.');
        }

        $rows = [];
        foreach (self::xml($sheet)->sheetData->row as $row) {
            $cells = [];
            foreach ($row->c as $c) {
                $index = self::columnIndex((string) $c['r']);
                $value = match ((string) $c['t']) {
                    's' => $shared[(int) $c->v] ?? '',
                    'inlineStr' => (string) $c->is->t,
                    default => (string) $c->v,
                };
                $cells[$index] = trim($value);
            }

            $values = [];
            for ($i = 0, $max = $cells ? max(array_keys($cells)) : -1; $i <= $max; $i++) {
                $values[] = $cells[$i] ?? '';
            }
            $place = (int) $row['r'];
            $place ? $rows[$place - 1] = $values : $rows[] = $values;
        }

        return $rows;
    }

    /** Path of the first sheet in workbook order. */
    private static function firstSheet(ZipArchive $zip): string
    {
        $workbook = self::xml($zip->getFromName('xl/workbook.xml'));
        $rels = self::xml($zip->getFromName('xl/_rels/workbook.xml.rels'));
        $id = (string) $workbook->sheets->sheet[0]->attributes('r', true)['id'];

        foreach ($rels->Relationship as $rel) {
            if ((string) $rel['Id'] === $id) {
                $target = ltrim((string) $rel['Target'], '/');

                return str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /** "C7" => 2 */
    private static function columnIndex(string $ref): int
    {
        $letters = preg_replace('/\d+/', '', $ref);
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return $index - 1;
    }

    private static function xml(string $xml): SimpleXMLElement
    {
        return new SimpleXMLElement($xml, LIBXML_NONET);
    }
}
