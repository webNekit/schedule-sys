<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Журнал изменений настроек (правила генератора, ограничения дисциплин, графики, корпуса,
 * календарь, звонки…): что было и что стало — для просмотра и отката.
 */
class SettingsChange extends Model
{
    protected $fillable = ['model', 'model_id', 'action', 'label', 'before', 'after', 'user_id', 'reverted_at'];

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
            'reverted_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
