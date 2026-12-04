<?php

namespace App\Imports;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use SplFileObject;
use XMLReader;
use ZipArchive;

class SpreadsheetRowStore
{
    private const COLUMN_COUNT = 14;

    private const TEMP_DIR = 'temp-imports';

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
     * Expand scientific notation numbers (e.g. "1.30122000123E+11") to plain decimal strings
     * without losing precision or leaking exponent digits.
     */
    public static function normalizeNumericString($value): string
    {
        if ($value === null) {
            return '';
        }

        $str = trim((string) $value);
        if (! preg_match('/^([+-]?)(\d+)(?:\.(\d+))?[eE]([+-]?\d+)$/', $str, $m)) {
            return $str;
        }

        $sign = $m[1] === '-' ? '-' : '';
        $intPart = $m[2];
        $fracPart = $m[3] ?? '';
        $exp = (int) $m[4];

        $digits = $intPart.$fracPart;
        $decimalPos = strlen($intPart) + $exp;

        if ($decimalPos <= 0) {
            $result = '0.'.str_repeat('0', -$decimalPos).$digits;
            $result = rtrim(rtrim($result, '0'), '.');
        } elseif ($decimalPos >= strlen($digits)) {
            $result = $digits.str_repeat('0', $decimalPos - strlen($digits));
        } else {
            $result = substr($digits, 0, $decimalPos).'.'.substr($digits, $decimalPos);
            $result = rtrim(rtrim($result, '0'), '.');
        }

        $result = ltrim($result, '0');
        if ($result === '' || str_starts_with($result, '.')) {
            $result = '0'.$result;
        }

        return $sign.$result;
    }

    /**
     * Stream-extract rows 2..N of an .xlsx or .csv file into a line-indexed .ndjson file.
     * Returns the number of extracted non-empty data rows, or null if fallback to PhpSpreadsheet is needed.
     * Always deletes any partial .ndjson file if extraction fails or bails out.
     */
    public static function extractToNdjson(string $sourceFullPath, string $ndjsonFullPath, string $extension): ?int
    {
        $ext = strtolower($extension);
        $result = null;

        try {
            if ($ext === 'csv') {
                $result = self::extractCsvToNdjson($sourceFullPath, $ndjsonFullPath);
            } elseif ($ext === 'xlsx') {
                $result = self::extractXlsxToNdjson($sourceFullPath, $ndjsonFullPath);
            }
        } catch (\Throwable $e) {
            $result = null;
        }

        if ($result === null && is_file($ndjsonFullPath)) {
            @unlink($ndjsonFullPath);
        }

        return $result;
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
     * Unified chunk reader: reads from extracted .ndjson if present, else falls back to PhpSpreadsheet ChunkReadFilter.
     *
     * @return array{rows: Collection, highest_row: int}
     */
    public static function readChunkWithFallback(string $tempPath, int $offset, int $limit): array
    {
        $ndjsonPath = self::ndjsonRelativePath($tempPath);

        if (Storage::exists($ndjsonPath)) {
            return [
                'rows' => self::readChunk(Storage::path($ndjsonPath), $offset, $limit),
                'highest_row' => 0,
            ];
        }

        $fullPath = Storage::path($tempPath);
        $reader = IOFactory::createReaderForFile($fullPath);
        $reader->setReadDataOnly(true);

        $chunkFilter = new ChunkReadFilter($offset, $limit);
        $reader->setReadFilter($chunkFilter);

        $spreadsheet = $reader->load($fullPath);
        $worksheet = $spreadsheet->getActiveSheet();
        $highestRow = $worksheet->getHighestRow();

        $rows = collect();
        for ($rowNum = $offset; $rowNum < $offset + $limit; $rowNum++) {
            if ($rowNum > $highestRow) {
                break;
            }

            $rowValues = [];
            for ($col = 1; $col <= self::COLUMN_COUNT; $col++) {
                $cell = $worksheet->getCellByColumnAndRow($col, $rowNum);
                $rowValues[] = $cell->isFormula() ? $cell->getCalculatedValue() : $cell->getValue();
            }
            $rows->put($rowNum, $rowValues);
        }

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet, $worksheet);

        return [
            'rows' => $rows,
            'highest_row' => $highestRow,
        ];
    }

    /**
     * Delete uploaded temp file along with extracted .ndjson and .state.json files.
     */
    public static function cleanup(?string $tempPath): void
    {
        if (! self::isSafeTempPath($tempPath)) {
            return;
        }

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

    /**
     * Sweep orphaned files in temp-imports/ older than $maxAgeSeconds (default 24 hours).
     */
    public static function sweepStaleFiles(int $maxAgeSeconds = 86400): void
    {
        $dir = Storage::path(self::TEMP_DIR);
        if (! is_dir($dir)) {
            return;
        }

        $cutoff = time() - $maxAgeSeconds;
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $fullPath = $dir.DIRECTORY_SEPARATOR.$entry;
            if (is_file($fullPath)) {
                $mtime = @filemtime($fullPath);
                if ($mtime !== false && $mtime < $cutoff) {
                    @unlink($fullPath);
                }
            }
        }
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

            $sharedStrings = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                $ssTmp = self::extractZipEntryToTempFile($zip, 'xl/sharedStrings.xml');
                if ($ssTmp === null) {
                    return null;
                }
                $tmpFiles[] = $ssTmp;
                $sharedStrings = self::parseSharedStrings($ssTmp);
            }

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

                        while ($reader->read()) {
                            if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'c') {
                                break;
                            }

                            if ($reader->nodeType !== XMLReader::ELEMENT) {
                                continue;
                            }

                            if ($reader->localName === 'f') {
                                $hasFormula = true;
                            } elseif ($reader->localName === 'v') {
                                $hasValue = true;
                                $rawValue = $reader->isEmptyElement ? '' : $reader->readString();
                            } elseif ($cellType === 'inlineStr' && $reader->localName === 'is' && ! $reader->isEmptyElement) {
                                $inlineValue .= self::readTextSkippingPhonetic($reader, 'is');
                            }
                        }

                        // Bail out to PhpSpreadsheet if a formula cell has no cached value (missing or empty <v>)
                        if ($hasFormula && (! $hasValue || trim($rawValue) === '')) {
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
                            // Expand scientific notation on numeric cells (e.g. long NIMs stored as 1.301E+11)
                            $decodedValue = ($cellType === '' || $cellType === 'n')
                                ? self::normalizeNumericString($rawValue)
                                : $rawValue;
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

    /**
     * Collect all <t> text inside a container element (<si> or <is>), skipping <rPh> phonetic runs.
     */
    private static function readTextSkippingPhonetic(XMLReader $reader, string $endLocalName): string
    {
        $text = '';
        $inPhonetic = false;

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === $endLocalName) {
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

            if ($reader->nodeType === XMLReader::ELEMENT && ! $inPhonetic && $reader->localName === 't' && ! $reader->isEmptyElement) {
                $text .= $reader->readString();
            }
        }

        return $text;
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

        try {
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
                    $strings[] = $reader->isEmptyElement
                        ? ''
                        : self::readTextSkippingPhonetic($reader, 'si');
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
