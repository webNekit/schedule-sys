<?php

declare(strict_types=1);

namespace App\Models;

use App\Http\Livewire\Admin\SchedulingRules;
use App\Traits\RecordsSettingsChanges;
use Illuminate\Database\Eloquent\Model;

class SchedulingRule extends Model
{
    use RecordsSettingsChanges;

    protected $fillable = [
        'key',
        'scope',
        'scope_id',
        'is_enabled',
        'severity',
        'params',
    ];

    protected function casts(): array
    {
        return [
            'scope_id' => 'integer',
            'is_enabled' => 'boolean',
            'params' => 'array',
        ];
    }

    public function auditLabel(): string
    {
        $labels = SchedulingRules::LABELS;
        $where = match ($this->scope) {
            'course' => $this->scope_id.' курс', 'group' => 'группа '.(Group::find($this->scope_id)?->name ?? $this->scope_id), 'department' => 'кафедра '.(Department::find($this->scope_id)?->name ?? $this->scope_id), default => 'глобально'
        };

        return 'Правило «'.($labels[$this->key] ?? $this->key).'» ('.$where.')';
    }
}
