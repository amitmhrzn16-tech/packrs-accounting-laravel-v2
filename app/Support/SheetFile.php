<?php

namespace App\Support;

use RuntimeException;
use ZipArchive;

/**
 * An Excel file written row by row, so ten thousand parcels need no more memory
 * than ten. Text is always written as text: a name that begins with "=" never
 * becomes a formula.
 */
class SheetFile
{
    public const MONEY = 1;

    public const BOLD = 2;

    /** @var list<array{name: string, path: string}> */
    private array $sheets = [];

    /**
     * @param  array<string, int>  $columns  heading => width
     * @param  iterable<list<string|int|float|bool|null>>  $rows  a float shows as money
     */
    public function add(string $name, array $columns, iterable $rows): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'sheet');
        $out = fopen($path, 'w') ?: throw new RuntimeException('No room to write the file.');
        fwrite($out, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>');
        foreach (array_values($columns) as $i => $width) {
            fwrite($out, sprintf('<col min="%1$d" max="%1$d" width="%2$d" customWidth="1"/>', $i + 1, $width));
        }
        fwrite($out, '</cols><sheetData>');
        $this->row($out, array_map('strval', array_keys($columns)), self::BOLD);
        $count = 1;
        foreach ($rows as $row) {
            $this->row($out, $row);
            $count++;
        }
        fwrite($out, '</sheetData><autoFilter ref="A1:'.$this->letters(count($columns)).$count.'"/></worksheet>');
        fclose($out);
        $this->sheets[] = ['name' => $name, 'path' => $path];
    }

    /** @return string where the file is. Whoever asked deletes it */
    public function save(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'book');
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The file could not be made.');
        }
        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $types = $sheets = $links = '';
        foreach ($this->sheets as $i => $sheet) {
            $n = $i + 1;
            $zip->addFile($sheet['path'], "xl/worksheets/sheet{$n}.xml");
            $types .= "<Override PartName=\"/xl/worksheets/sheet{$n}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
            $sheets .= "<sheet name=\"{$this->text($sheet['name'])}\" sheetId=\"{$n}\" r:id=\"rId{$n}\"/>";
            $links .= "<Relationship Id=\"rId{$n}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet{$n}.xml\"/>";
        }
        $zip->addFromString('[Content_Types].xml', $head.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'.$types.'</Types>');
        $zip->addFromString('_rels/.rels', $head.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', $head.'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$sheets.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', $head.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$links.'<Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        // In the order of the constants above: plain, money, bold.
        $zip->addFromString('xl/styles.xml', $head.'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs>'
            .'<cellXfs count="3"><xf xfId="0"/><xf xfId="0" numFmtId="4" applyNumberFormat="1"/><xf xfId="0" fontId="1" applyFont="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
        $zip->close();
        array_map(fn (array $sheet) => unlink($sheet['path']), $this->sheets);
        $this->sheets = [];

        return $path;
    }

    /** @param  resource  $out */
    private function row($out, array $cells, int $style = 0): void
    {
        $xml = $style === self::BOLD ? '<row ht="45" customHeight="1">' : '<row>';
        foreach ($cells as $cell) {
            $xml .= match (true) {
                $cell === null || $cell === '' => '<c/>',
                is_bool($cell) => '<c t="inlineStr"><is><t>'.($cell ? 'Yes' : 'No').'</t></is></c>',
                is_int($cell) => "<c><v>{$cell}</v></c>",
                is_float($cell) => '<c s="'.self::MONEY.'"><v>'.json_encode(round($cell, 2)).'</v></c>',
                default => '<c t="inlineStr"'.($style ? " s=\"{$style}\"" : '').'><is><t xml:space="preserve">'.$this->text((string) $cell).'</t></is></c>',
            };
        }
        fwrite($out, $xml.'</row>');
    }

    private function text(string $value): string
    {
        // Excel refuses the whole file over one control character.
        return htmlspecialchars((string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub($value)), ENT_XML1 | ENT_QUOTES);
    }

    private function letters(int $n): string
    {
        return ($n > 26 ? chr(64 + intdiv($n - 1, 26)) : '').chr(65 + ($n - 1) % 26);
    }
}
