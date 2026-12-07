<?php

declare(strict_types=1);

namespace App\Services\Settings;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Резервные копии базы (SQLite) из интерфейса: создать, скачать, восстановить. Перед
 * восстановлением автоматически делается копия текущего состояния — вернуться можно всегда.
 */
class DatabaseBackupService
{
    public function supported(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite' && $this->databasePath() !== null;
    }

    public function directory(): string
    {
        $dir = storage_path('app/backups');
        File::ensureDirectoryExists($dir);

        return $dir;
    }

    /** @return array<int, array{name: string, size: int, time: int}> */
    public function list(): array
    {
        return collect(File::files($this->directory()))
            ->filter(fn ($f) => $f->getExtension() === 'sqlite')
            ->map(fn ($f) => ['name' => $f->getFilename(), 'size' => $f->getSize(), 'time' => $f->getMTime()])
            ->sortByDesc('time')->values()->all();
    }

    /** Создать копию (VACUUM INTO — целостный снимок даже во время работы). */
    public function create(string $reason = 'вручную'): string
    {
        $this->ensureSupported();
        $slug = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '-', mb_strtolower($reason)), '-') ?: 'копия';
        $name = 'backup-'.now()->format('Y-m-d_His').'-'.mb_substr($slug, 0, 40).'.sqlite';
        $path = $this->directory().DIRECTORY_SEPARATOR.$name;
        DB::statement('VACUUM INTO ?', [$path]);

        return $name;
    }

    public function path(string $name): string
    {
        $name = basename($name);
        $path = $this->directory().DIRECTORY_SEPARATOR.$name;
        if (! str_ends_with($name, '.sqlite') || ! File::exists($path)) {
            throw new RuntimeException('Копия не найдена');
        }

        return $path;
    }

    /** Загрузить файл копии (проверяется, что это база SQLite). */
    public function import(string $uploadedPath, string $originalName): string
    {
        if (File::get($uploadedPath, false) === '' || ! str_starts_with((string) file_get_contents($uploadedPath, false, null, 0, 16), 'SQLite format 3')) {
            throw new RuntimeException('Это не файл базы SQLite');
        }
        $name = 'backup-'.now()->format('Y-m-d_His').'-загружена.sqlite';
        File::copy($uploadedPath, $this->directory().DIRECTORY_SEPARATOR.$name);

        return $name;
    }

    /**
     * Восстановить базу из копии. Сначала — автоматическая копия текущего состояния.
     *
     * @return string имя автоматической копии «до восстановления»
     */
    public function restore(string $name): string
    {
        $this->ensureSupported();
        $source = $this->path($name);
        $check = new \PDO('sqlite:'.$source);
        if ($check->query('PRAGMA integrity_check')->fetchColumn() !== 'ok' || ! $check->query("SELECT name FROM sqlite_master WHERE name = 'migrations'")->fetchColumn()) {
            throw new RuntimeException('Копия повреждена или это не база расписания');
        }
        $check = null;
        $before = $this->create('до восстановления');
        $target = $this->databasePath();
        DB::disconnect();
        File::copy($source, $target.'.restoring');
        File::move($target.'.restoring', $target);
        foreach (['-wal', '-shm', '-journal'] as $suffix) {
            if (File::exists($target.$suffix)) {
                File::delete($target.$suffix);
            }
        }
        DB::reconnect();

        return $before;
    }

    public function delete(string $name): void
    {
        File::delete($this->path($name));
    }

    private function databasePath(): ?string
    {
        $db = (string) config('database.connections.'.config('database.default').'.database');

        return $db !== '' && $db !== ':memory:' && File::exists($db) ? $db : null;
    }

    private function ensureSupported(): void
    {
        if (! $this->supported()) {
            throw new RuntimeException('Резервные копии из интерфейса доступны только для базы SQLite');
        }
    }
}
