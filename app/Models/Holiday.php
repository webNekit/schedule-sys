<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsSettingsChanges;
use Illuminate\Database\Eloquent\Model;

class Holiday extends Model
{
    use RecordsSettingsChanges;

    protected $fillable = [
        'date',
        'name',
        'type',
        'description',
        'year',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'year' => 'integer',
        ];
    }

    public function auditLabel(): string
    {
        return 'Праздник '.$this->date?->format('d.m.Y').($this->name ? ' «'.$this->name.'»' : '');
    }
}
