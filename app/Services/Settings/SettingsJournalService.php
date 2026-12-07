<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Models\SettingsChange;
use App\Services\Schedule\DisciplineRuleBook;
use App\Support\SchoolCalendar;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Откат записи журнала настроек: изменение — вернуть прежние значения полей; создание —
 * удалить запись; удаление — восстановить запись как была. Сам откат тоже пишется в журнал.
 */
class SettingsJournalService
{
    public function revert(SettingsChange $change): string
    {
        if ($change->reverted_at) {
            throw new RuntimeException('Уже откачено');
        }
        $class = $change->model;
        if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            throw new RuntimeException('Неизвестный тип настройки');
        }
        /** @var Model $prototype */
        $prototype = new $class;
        $table = $prototype->getTable();
        $key = $prototype->getKeyName();

        DB::transaction(function () use ($change, $class, $table, $key): void {
            $before = (array) $change->before;
            $after = (array) $change->after;
            switch ($change->action) {
                case 'updated':
                    if (! DB::table($table)->where($key, $change->model_id)->exists()) {
                        throw new RuntimeException('Запись уже удалена — откатить изменение нельзя');
                    }
                    DB::table($table)->where($key, $change->model_id)->update($before + ($this->hasUpdatedAt($table) ? ['updated_at' => now()] : []));
                    break;
                case 'created':
                    DB::table($table)->where($key, $change->model_id)->delete();
                    break;
                case 'deleted':
                    if (DB::table($table)->where($key, $change->model_id)->exists()) {
                        throw new RuntimeException('Запись с таким номером уже есть');
                    }
                    DB::table($table)->insert($before + ($this->hasUpdatedAt($table) ? ['created_at' => now(), 'updated_at' => now()] : []));
                    break;
                default:
                    throw new RuntimeException('Это действие не откатывается');
            }
            $change->update(['reverted_at' => now()]);
            SettingsChange::create([
                'model' => $class, 'model_id' => $change->model_id, 'action' => 'reverted',
                'label' => mb_substr('Откат: '.$change->label, 0, 250),
                'before' => $change->action === 'deleted' ? null : $after,
                'after' => $change->action === 'created' ? null : $before,
                'user_id' => auth()->id(),
            ]);
        });

        DisciplineRuleBook::flush();
        SchoolCalendar::flush();

        return 'Откачено: '.$change->label;
    }

    private function hasUpdatedAt(string $table): bool
    {
        static $cache = [];

        return $cache[$table] ??= Schema::hasColumn($table, 'updated_at');
    }
}
