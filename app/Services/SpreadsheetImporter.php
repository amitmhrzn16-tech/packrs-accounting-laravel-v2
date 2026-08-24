<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;

class SpreadsheetImporter
{
    /**
     * Parse an uploaded spreadsheet (xlsx/xls/csv) into an array of associative
     * rows keyed by the lowercased header names from the first row.
     *
     * @return array{headers: string[], rows: array<int, array<string, string>>}
     */
    public static function parse(UploadedFile $file): array
    {
        $path = $file->getRealPath();
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        $sheet = $spreadsheet->getActiveSheet();
        $matrix = $sheet->toArray(null, true, true, false);

        if (empty($matrix)) {
            return ['headers' => [], 'rows' => []];
        }

        $rawHeaders = array_shift($matrix);
        $headers = [];
        foreach ($rawHeaders as $h) {
            $headers[] = self::normalizeHeader((string) ($h ?? ''));
        }

        $rows = [];
        foreach ($matrix as $r) {
            $assoc = [];
            $hasAny = false;
            foreach ($headers as $i => $key) {
                if ($key === '') {
                    continue;
                }
                $value = $r[$i] ?? null;
                $value = is_string($value) ? trim($value) : $value;
                if ($value !== null && $value !== '') {
                    $hasAny = true;
                }
                $assoc[$key] = $value;
            }
            if ($hasAny) {
                $rows[] = $assoc;
            }
        }

        return ['headers' => array_values(array_filter($headers, fn ($h) => $h !== '')), 'rows' => $rows];
    }

    /** Normalize a header cell: lowercase, spaces → underscores, strip stray chars. */
    private static function normalizeHeader(string $raw): string
    {
        $h = strtolower(trim($raw));
        $h = preg_replace('/[^\p{L}\p{N}_ ]+/u', '', $h) ?? '';
        $h = preg_replace('/\s+/', '_', $h) ?? '';

        return trim($h, '_');
    }
}
