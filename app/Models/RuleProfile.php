<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsSettingsChanges;
use Illuminate\Database\Eloquent\Model;

/**
 * Профиль правил генератора: снимок строк scheduling_rules под названием («Обычная неделя»,
 * «Сессия»). Выбирается в окне генерации — генерация идёт по нему, основные правила не меняются.
 */
class RuleProfile extends Model
{
    use RecordsSettingsChanges;

    protected $fillable = ['name', 'description', 'rules', 'created_by'];

    protected function casts(): array
    {
        return ['rules' => 'array'];
    }

    public function auditLabel(): string
    {
        return 'Профиль правил «'.$this->name.'»';
    }
}
