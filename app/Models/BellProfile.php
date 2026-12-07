<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsSettingsChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Расписание звонков («Основное», «Сокращённое» …); на день задаётся в календаре. */
class BellProfile extends Model
{
    use RecordsSettingsChanges;

    protected $fillable = ['name', 'is_default'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean'];
    }

    public function bells(): HasMany
    {
        return $this->hasMany(BellSchedule::class)->orderBy('lesson_number');
    }

    private static ?int $defaultCache = null;

    private static bool $defaultLoaded = false;

    protected static function booted(): void
    {
        $flush = function (): void {
            self::$defaultLoaded = false;
            self::$defaultCache = null;
        };
        static::saved($flush);
        static::deleted($flush);
    }

    /** Основное расписание звонков (кэш на запрос; без таблицы — null). */
    public static function cachedDefaultId(): ?int
    {
        if (! self::$defaultLoaded) {
            try {
                self::$defaultCache = static::defaultId();
            } catch (\Throwable) {
                self::$defaultCache = null;
            }
            self::$defaultLoaded = true;
        }

        return self::$defaultCache;
    }

    public static function flushCache(): void
    {
        self::$defaultLoaded = false;
        self::$defaultCache = null;
    }

    public static function defaultId(): ?int
    {
        return static::where('is_default', true)->value('id') ?? static::min('id');
    }

    public function auditLabel(): string
    {
        return 'Звонки «'.$this->name.'»';
    }
}
