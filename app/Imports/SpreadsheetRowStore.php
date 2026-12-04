<?php

namespace App\Imports;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use SplFileObject;
use XMLReader;
use ZipArchive;

class SpreadsheetRowStore
{
    private const COLUMN_COUNT = 14;

    /**
     * Validate that a temporary import path stays strictly inside temp-imports/.
     */
    public static function isSafeTempPath(?string $tempPath): bool
    {
        if (! $tempPath || str_contains($tempPath, "\0") || str_contains($tempPath, '..')) {
            return false;
        }

        return (bool) preg_match('#^temp-imports/[A-Za-z0-9._-]+$#', $tempPath);
    }

    public static function ndjsonRelativePath(string $tempPath): string
    {
        return $tempPath.'.ndjson';
    }

    public static function stateRelativePath(string $tempPath): string
    {
        return $tempPath.'.state.json';
    }

    /**
     * Stream-extract rows 2..N of an .xlsx or .csv file into a line-indexed .ndjson file.
     * Returns the number of extracted non-empty data rows, or null if fallback to PhpSpreadsheet is needed.
     */
    public static function extractToNdjson(string $sourceFullPath, string $ndjsonFullPath, string $extension): ?int
    {
        $ext = strtolower($extension);

        try {
            if ($ext === 'csv') {
                return self::extractCsvToNdjson($sourceFullPath, $ndjsonFullPath);
            }

            if ($ext === 'xlsx') {
                return self::extractXlsxToNdjson($sourceFullPath, $ndjsonFullPath);
            }
        } catch (\Throwable $e) {
            if (is_file($ndjsonFullPath)) {
                @unlink($ndjsonFullPath);
            }

            return null;
        }

        return null;
    }

    /**
     * Read a specific chunk (1-based data offset starting at 2) from an extracted .ndjson file.
     * Returns Collection keyed by exact Excel row number.
     */
    public static function readChunk(string $ndjsonFullPath, int $offset, int $limit): Collection
    {
        $collection = collect();
        $startLineIndex = max(0, $offset - 2);

        $file = new SplFileObject($ndjsonFullPath, 'r');
        $file->seek($startLineIndex);

        $read = 0;
        while (! $file->eof() && $read < $limit) {
            $line = $file->current();
            $file->next();

            if ($line === false || trim($line) === '') {
                continue;
            }

            $decoded = json_decode($line, true);
            if (is_array($decoded) && isset($decoded[0], $decoded[1]) && is_array($decoded[1])) {
                $collection->put((int) $decoded[0], $decoded[1]);
                $read++;
            }
        }

        return $collection;
    }

    /**
     * Load chunk processing state from disk instead of database/cookie session.
     */
    public static function loadState(string $tempPath): array
    {
        $statePath = self::stateRelativePath($tempPath);
        if (! Storage::exists($statePath)) {
            return self::defaultState();
        }

        $raw = Storage::get($statePath);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? array_merge(self::defaultState(), $decoded) : self::defaultState();
    }

    /**
     * Save chunk processing state atomically to disk.
     */
    public static function saveState(string $tempPath, array $state): void
    {
        $statePath = self::stateRelativePath($tempPath);
        $fullPath = Storage::path($statePath);
        $dir = dirname($fullPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $tmpFile = $fullPath.'.'.uniqid('tmp_', true);
        file_put_contents($tmpFile, json_encode($state, JSON_UNESCAPED_UNICODE));
        rename($tmpFile, $fullPath);
    }

    /**
     * Delete uploaded temp file along with extracted .ndjson and .state.json files.
     */
    public static function cleanup(string $tempPath): void
    {
        $paths = [
            $tempPath,
            self::ndjsonRelativePath($tempPath),
            self::stateRelativePath($tempPath),
        ];

        foreach ($paths as $path) {
            if (Storage::exists($path)) {
                Storage::delete($path);
            }
        }
    }

    private static function defaultState(): array
    {
        return [
            'validate_processed_keys' => [],
            'validate_valid_count' => 0,
            'validate_last_offset' => 0,
            'import_processed_keys' => [],
            'import_valid_count' => 0,
            'import_last_offset' => 0,
        ];
    }

    private static function extractCsvToNdjson(string $sourceFullPath, string $ndjsonFullPath): ?int
    {
        $in = @fopen($sourceFullPath, 'r');
        if (! $in) {
            return null;
        }

        $out = @fopen($ndjsonFullPath, 'w');
        if (! $out) {
            fclose($in);

            return null;
        }

        try {
            $firstLine = fgets($in);
            if ($firstLine === false) {
                return 0;
            }

            $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
            $rowNum = 1;
            $dataRowCount = 0;

            while (($row = fgetcsv($in, 0, $delimiter)) !== false) {
                $rowNum++;
                $cols = array_fill(0, self::COLUMN_COUNT, null);
                $hasData = false;

                for ($c = 0; $c < self::COLUMN_COUNT; $c++) {
                    if (array_key_exists($c, $row)) {
                        $val = $row[$c];
                        if ($val !== null && trim((string) $val) !== '') {
                            $hasData = true;
                        }
                        $cols[$c] = $val;
                    }
                }

                if (! $hasData) {
                    continue;
                }

                fwrite($out, json_encode([$rowNum, $cols], JSON_UNESCAPED_UNICODE)."\n");
                $dataRowCount++;
            }

            return $dataRowCount;
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    private static function extractXlsxToNdjson(string $sourceFullPath, string $ndjsonFullPath): ?int
    {
        if (! class_exists(ZipArchive::class) || ! class_exists(XMLReader::class)) {
            return null;
        }

        $zip = new ZipArchive;
        if ($zip->open($sourceFullPath) !== true) {
            return null;
        }

        $tmpFiles = [];

        try {
            $sheetEntry = self::resolveFirstSheetPath($zip);
            if ($sheetEntry === null || $zip->locateName($sheetEntry) === false) {
                return null;
            }

            // 1. Parse sharedStrings.xml (optional)
            $sharedStrings = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                $ssTmp = self::extractZipEntryToTempFile($zip, 'xl/sharedStrings.xml');
                if ($ssTmp === null) {
                    return null;
                }
                $tmpFiles[] = $ssTmp;
                $sharedStrings = self::parseSharedStrings($ssTmp);
            }

            // 2. Stream first worksheet XML directly to NDJSON
            $sheetTmp = self::extractZipEntryToTempFile($zip, $sheetEntry);
            if ($sheetTmp === null) {
                return null;
            }
            $tmpFiles[] = $sheetTmp;

            $out = @fopen($ndjsonFullPath, 'w');
            if (! $out) {
                return null;
            }

            $reader = new XMLReader;
            if (! $reader->open($sheetTmp, null, LIBXML_NONET | LIBXML_COMPACT)) {
                fclose($out);

                return null;
            }

            $dataRowCount = 0;
            $rowNum = 0;

            try {
                while ($reader->read()) {
                    if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'row') {
                        continue;
                    }

                    $rAttr = $reader->getAttribute('r');
                    $rowNum = $rAttr !== null ? (int) $rAttr : ($rowNum + 1);

                    if ($reader->isEmptyElement) {
                        continue;
                    }

                    $rowValues = array_fill(0, self::COLUMN_COUNT, null);
                    $nextColIdx = 0;
                    $hasData = false;

                    while ($reader->read()) {
                        if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'row') {
                            break;
                        }

                        if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'c') {
                            continue;
                        }

                        $cellRef = $reader->getAttribute('r');
                        $colIdx = $cellRef !== null ? self::colRefToIndex($cellRef) : $nextColIdx;
                        $nextColIdx = $colIdx + 1;

                        if ($reader->isEmptyElement || $colIdx < 0 || $colIdx >= self::COLUMN_COUNT) {
                            continue;
                        }

                        $cellType = $reader->getAttribute('t') ?? '';
                        $hasFormula = false;
                        $hasValue = false;
                        $rawValue = '';
                        $inlineValue = '';
                        $inPhonetic = false;

                        while ($reader->read()) {
                            if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'c') {
                                break;
                            }

                            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'rPh') {
                                if (! $reader->isEmptyElement) {
                                    $inPhonetic = true;
                                }

                                continue;
                            }

                            if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'rPh') {
                                $inPhonetic = false;

                                continue;
                            }

                            if ($reader->nodeType !== XMLReader::ELEMENT) {
                                continue;
                            }

                            if ($reader->localName === 'f') {
                                $hasFormula = true;
                            } elseif ($reader->localName === 'v') {
                                $hasValue = true;
                                $rawValue = $reader->isEmptyElement ? '' : $reader->readString();
                            } elseif ($cellType === 'inlineStr' && ! $inPhonetic && $reader->localName === 't') {
                                if (! $reader->isEmptyElement) {
                                    $inlineValue .= $reader->readString();
                                }
                            }
                        }

                        // If a cell contains a formula without a cached value, bail out to PhpSpreadsheet
                        if ($hasFormula && ! $hasValue) {
                            return null;
                        }

                        $decodedValue = null;
                        if ($cellType === 's') {
                            $decodedValue = $hasValue ? ($sharedStrings[(int) $rawValue] ?? '') : null;
                        } elseif ($cellType === 'inlineStr') {
                            $decodedValue = $inlineValue;
                        } elseif ($cellType === 'b') {
                            $decodedValue = $hasValue ? ($rawValue === '1' ? '1' : '0') : null;
                        } elseif ($hasValue) {
                            $decodedValue = $rawValue;
                        }

                        if ($decodedValue !== null && trim((string) $decodedValue) !== '') {
                            $hasData = true;
                        }

                        $rowValues[$colIdx] = $decodedValue;
                    }

                    if ($rowNum >= 2 && $hasData) {
                        fwrite($out, json_encode([$rowNum, $rowValues], JSON_UNESCAPED_UNICODE)."\n");
                        $dataRowCount++;
                    }
                }
            } finally {
                $reader->close();
                fclose($out);
            }

            return $dataRowCount;
        } finally {
            $zip->close();
            foreach ($tmpFiles as $tmpFile) {
                if (is_file($tmpFile)) {
                    @unlink($tmpFile);
                }
            }
        }
    }

    private static function resolveFirstSheetPath(ZipArchive $zip): ?string
    {
        $fallback = 'xl/worksheets/sheet1.xml';

        $workbookXml = $zip->getFromName('xl/workbook.xml');
        $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');

        if ($workbookXml === false || $relsXml === false) {
            return $zip->locateName($fallback) !== false ? $fallback : null;
        }

        $relId = null;
        $wb = @simplexml_load_string($workbookXml, 'SimpleXMLElement', LIBXML_NONET);
        if ($wb) {
            $wb->registerXPathNamespace('main', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $sheets = $wb->xpath('//main:sheets/main:sheet');
            if (! empty($sheets)) {
                $attrs = $sheets[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                if (isset($attrs['id'])) {
                    $relId = (string) $attrs['id'];
                }
            }
        }

        if ($relId === null) {
            return $zip->locateName($fallback) !== false ? $fallback : null;
        }

        $rels = @simplexml_load_string($relsXml, 'SimpleXMLElement', LIBXML_NONET);
        if ($rels) {
            foreach ($rels->Relationship as $rel) {
                if ((string) $rel['Id'] === $relId) {
                    $target = ltrim((string) $rel['Target'], '/');
                    if (! str_starts_with($target, 'xl/')) {
                        $target = 'xl/'.ltrim($target, './');
                    }

                    return $target;
                }
            }
        }

        return $zip->locateName($fallback) !== false ? $fallback : null;
    }

    private static function extractZipEntryToTempFile(ZipArchive $zip, string $entryName): ?string
    {
        $stream = $zip->getStream($entryName);
        if (! $stream) {
            return null;
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'plps_xlsx_');
        if ($tmpPath === false) {
            fclose($stream);

            return null;
        }

        $out = @fopen($tmpPath, 'wb');
        if (! $out) {
            fclose($stream);
            @unlink($tmpPath);

            return null;
        }

        stream_copy_to_stream($stream, $out);
        fclose($stream);
        fclose($out);

        return $tmpPath;
    }

    private static function parseSharedStrings(string $filePath): array
    {
        $strings = [];
        $reader = new XMLReader;
        if (! $reader->open($filePath, null, LIBXML_NONET | LIBXML_COMPACT)) {
            return $strings;
        }

        $inSi = false;
        $inPhonetic = false;
        $current = '';

        try {
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
                    $current = '';
                    if ($reader->isEmptyElement) {
                        $strings[] = '';
                    } else {
                        $inSi = true;
                    }

                    continue;
                }

                if (! $inSi) {
                    continue;
                }

                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'rPh') {
                    if (! $reader->isEmptyElement) {
                        $inPhonetic = true;
                    }

                    continue;
                }

                if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'rPh') {
                    $inPhonetic = false;

                    continue;
                }

                if ($reader->nodeType === XMLReader::ELEMENT && ! $inPhonetic && $reader->localName === 't') {
                    if (! $reader->isEmptyElement) {
                        $current .= $reader->readString();
                    }

                    continue;
                }

                if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'si') {
                    $strings[] = $current;
                    $inSi = false;
                }
            }
        } finally {
            $reader->close();
        }

        return $strings;
    }

    private static function colRefToIndex(string $cellRef): int
    {
        $letters = preg_replace('/[^A-Za-z]/', '', $cellRef);
        if ($letters === '') {
            return -1;
        }

        $letters = strtoupper($letters);
        $index = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $index = ($index * 26) + (ord($letters[$i]) - ord('A') + 1);
        }

        return $index - 1;
    }
}
