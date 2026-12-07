<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsSettingsChanges;
use Illuminate\Database\Eloquent\Model;

class SystemSetting extends Model
{
    use RecordsSettingsChanges;

    protected $fillable = [
        'key',
        'value',
        'type',
        'group',
        'label',
        'description',
        'is_editable',
    ];

    protected function casts(): array
    {
        return [
            'is_editable' => 'boolean',
        ];
    }

    public function auditLabel(): string
    {
        return 'Настройка «'.($this->label ?: $this->key).'»';
    }
}
