<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Schedule\DisciplineRuleBook;
use App\Traits\RecordsSettingsChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ограничения дисциплины по названию — сразу для всех учебных планов и групп:
 * допустимые дни недели и пары, не больше N пар в день, только сдвоенной, тип аудитории.
 */
class DisciplineRule extends Model
{
    use RecordsSettingsChanges;

    protected $fillable = ['name_key', 'title', 'allowed_days', 'allowed_pairs', 'max_per_day', 'only_double', 'room_type_id', 'note'];

    protected function casts(): array
    {
        return [
            'allowed_days' => 'array',
            'allowed_pairs' => 'array',
            'max_per_day' => 'integer',
            'only_double' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn () => DisciplineRuleBook::flush());
        static::deleted(fn () => DisciplineRuleBook::flush());
    }

    /** Ключ названия: без регистра, лишних пробелов и «ё». */
    public static function keyFor(?string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace('ё', 'е', mb_strtolower((string) $name))));
    }

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(RoomType::class);
    }

    public function auditLabel(): string
    {
        return 'Ограничения дисциплины «'.$this->title.'»';
    }
}
