<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\SettingsChange;
use Illuminate\Database\Eloquent\Model;

/**
 * Пишет каждое создание / изменение / удаление модели настроек в журнал settings_changes.
 * Модель может ограничить отслеживаемые поля свойством $auditAttributes и задать подпись
 * методом auditLabel(). Запись можно временно выключить: RecordsSettingsChanges::$auditPaused.
 */
trait RecordsSettingsChanges
{
    public static bool $auditPaused = false;

    public static function bootRecordsSettingsChanges(): void
    {
        static::created(fn (Model $model) => $model->writeAudit('created', null, $model->auditValues($model->getAttributes())));
        static::updated(function (Model $model) {
            $changed = array_keys($model->getChanges());
            $tracked = $model->auditTracked();
            $fields = $tracked ? array_intersect($changed, $tracked) : array_diff($changed, ['updated_at', 'created_at']);
            if (! $fields) {
                return;
            }
            $before = [];
            $after = [];
            foreach ($fields as $field) {
                $before[$field] = $model->getRawOriginal($field);
                $after[$field] = $model->getAttributes()[$field] ?? null;
            }
            $model->writeAudit('updated', $before, $after);
        });
        static::deleted(fn (Model $model) => $model->writeAudit('deleted', $model->auditValues($model->getRawOriginal() ?: $model->getAttributes()), null));
    }

    /** @return array<int, string> */
    public function auditTracked(): array
    {
        return property_exists($this, 'auditAttributes') ? $this->auditAttributes : [];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function auditValues(array $attributes): array
    {
        $tracked = $this->auditTracked();
        if ($tracked) {
            $attributes = array_intersect_key($attributes, array_flip(array_merge($tracked, [$this->getKeyName()])));
        }

        return array_diff_key($attributes, array_flip(['created_at', 'updated_at']));
    }

    public function auditLabel(): string
    {
        return class_basename($this).' #'.$this->getKey();
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    protected function writeAudit(string $action, ?array $before, ?array $after): void
    {
        if (static::$auditPaused) {
            return;
        }
        // Для моделей с выборочными полями создание и удаление не пишем (это не настройка, а сама запись).
        if ($this->auditTracked() && $action !== 'updated' && ! ($this->auditCreateDelete ?? false)) {
            return;
        }
        try {
            SettingsChange::create([
                'model' => static::class,
                'model_id' => $this->getKey(),
                'action' => $action,
                'label' => mb_substr($this->auditLabel(), 0, 250),
                'before' => $before,
                'after' => $after,
                'user_id' => auth()->id(),
            ]);
        } catch (\Throwable) {
            // Журнал не должен ломать сохранение настроек (например, до миграции).
        }
    }
}
