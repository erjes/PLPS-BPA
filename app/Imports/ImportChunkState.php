<?php

namespace App\Imports;

use Illuminate\Support\Facades\Storage;

class ImportChunkState
{
    private string $tempPath;

    private array $data;

    private function __construct(string $tempPath, array $data)
    {
        $this->tempPath = $tempPath;
        $this->data = array_merge(self::defaultData(), $data);
    }

    public static function forTempPath(string $tempPath): self
    {
        $statePath = SpreadsheetRowStore::stateRelativePath($tempPath);
        if (! Storage::exists($statePath)) {
            return new self($tempPath, []);
        }

        $raw = Storage::get($statePath);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return new self($tempPath, is_array($decoded) ? $decoded : []);
    }

    public function initialize(): self
    {
        $this->data = self::defaultData();
        $this->save();

        return $this;
    }

    public function resetValidation(): void
    {
        $this->data['validate_processed_keys'] = [];
        $this->data['validate_valid_count'] = 0;
        $this->data['validate_last_offset'] = 0;
        $this->data['validate_chunk_errors'] = [];
    }

    public function isValidateChunkProcessed(int $offset): bool
    {
        return $offset > 2 && $offset <= (int) $this->data['validate_last_offset'];
    }

    public function getValidateChunkErrors(int $offset): array
    {
        return $this->data['validate_chunk_errors'][(string) $offset] ?? [];
    }

    public function recordValidateChunk(int $offset, array $processedKeys, int $validCount, array $errors): void
    {
        $this->data['validate_processed_keys'] = $processedKeys;
        $this->data['validate_valid_count'] = (int) $this->data['validate_valid_count'] + $validCount;
        $this->data['validate_last_offset'] = $offset;
        $this->data['validate_chunk_errors'][(string) $offset] = $errors;
        $this->save();
    }

    public function isImportChunkCommitted(int $offset): bool
    {
        return $offset <= (int) $this->data['import_last_offset'];
    }

    public function isImportCompleted(): bool
    {
        return (bool) $this->data['import_completed'];
    }

    public function recordImportChunk(int $offset, array $processedKeys, int $validCount): void
    {
        $this->data['import_processed_keys'] = $processedKeys;
        $this->data['import_valid_count'] = (int) $this->data['import_valid_count'] + $validCount;
        $this->data['import_last_offset'] = $offset;
        $this->save();
    }

    public function markImportCompleted(): void
    {
        $this->data['import_completed'] = true;
        $this->save();
    }

    public function getProcessedKeys(string $mode): array
    {
        return $mode === 'validate'
            ? $this->data['validate_processed_keys']
            : $this->data['import_processed_keys'];
    }

    public function getImportValidCount(): int
    {
        return (int) $this->data['import_valid_count'];
    }

    public function save(): void
    {
        $statePath = SpreadsheetRowStore::stateRelativePath($this->tempPath);
        $fullPath = Storage::path($statePath);
        $dir = dirname($fullPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $tmpFile = $fullPath.'.'.uniqid('tmp_', true);
        file_put_contents($tmpFile, json_encode($this->data, JSON_UNESCAPED_UNICODE));
        rename($tmpFile, $fullPath);
    }

    private static function defaultData(): array
    {
        return [
            'validate_processed_keys' => [],
            'validate_valid_count' => 0,
            'validate_last_offset' => 0,
            'validate_chunk_errors' => [],
            'import_processed_keys' => [],
            'import_valid_count' => 0,
            'import_last_offset' => 0,
            'import_completed' => false,
        ];
    }
}
