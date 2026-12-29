<?php

declare(strict_types=1);

namespace App\Services\Curriculum;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class WorkloadPreviewStore
{
    private const SESSION = 'workload_preview_key';

    /**
     * @param  array{
     *     storedFile: string,
     *     sheet: string,
     *     headers: list<string>,
     *     columns: array<string, int|string|null>,
     *     rows: list<array<string, mixed>>,
     *     selected: array<int, bool>,
     *     focus: int|null
     * }  $payload
     */
    public function save(array $payload): void
    {
        Storage::disk('local')->put($this->path(), json_encode($payload, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return array{
     *     storedFile: string,
     *     sheet: string,
     *     headers: list<string>,
     *     columns: array<string, int|string|null>,
     *     rows: list<array<string, mixed>>,
     *     selected: array<int, bool>,
     *     focus: int|null
     * }|null
     */
    public function current(): ?array
    {
        $path = $this->path(false);
        if ($path === null || ! Storage::disk('local')->exists($path)) {
            return null;
        }
        $decoded = json_decode((string) Storage::disk('local')->get($path), true);
        if (! is_array($decoded)) {
            return null;
        }

        return [
            'storedFile' => (string) ($decoded['storedFile'] ?? ''),
            'sheet' => (string) ($decoded['sheet'] ?? ''),
            'headers' => is_array($decoded['headers'] ?? null) ? array_values($decoded['headers']) : [],
            'columns' => is_array($decoded['columns'] ?? null) ? $decoded['columns'] : [],
            'rows' => is_array($decoded['rows'] ?? null) ? array_values($decoded['rows']) : [],
            'selected' => is_array($decoded['selected'] ?? null) ? $decoded['selected'] : [],
            'focus' => isset($decoded['focus']) ? (int) $decoded['focus'] : null,
        ];
    }

    private function path(bool $create = true): ?string
    {
        $prefix = 'u'.(auth()->id() ?? 0).'-';
        $key = session(self::SESSION);
        if (! is_string($key) || ! str_starts_with($key, $prefix)) {
            if (! $create) {
                return null;
            }
            $key = $prefix.Str::uuid();
            session([self::SESSION => $key]);
        }

        return 'workload-imports/'.$key.'.json';
    }
}
