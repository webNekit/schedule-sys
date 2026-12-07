<?php

declare(strict_types=1);

namespace App\Http\Livewire\Admin;

use App\Models\BellProfile;
use App\Models\BellSchedule;
use App\Models\CalendarDay;
use App\Models\DisciplineRule;
use App\Models\Group;
use App\Models\Holiday;
use App\Models\Room;
use App\Models\RuleProfile;
use App\Models\SchedulingRule;
use App\Models\SettingsChange;
use App\Models\SystemSetting;
use App\Models\Teacher;
use App\Models\TeacherBuilding;
use App\Models\TeacherRoom;
use App\Services\Settings\SettingsJournalService;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Управление → «Журнал настроек»: кто, когда и что поменял в правилах, ограничениях, графиках,
 * корпусах, календаре, звонках. Любое изменение можно откатить.
 */
#[Layout('components.layouts.app')]
class SettingsJournal extends Component
{
    use WithPagination;

    #[Url(as: 'type')]
    public string $type = '';

    #[Url(as: 'q')]
    public string $search = '';

    public ?string $notice = null;

    public ?string $error = null;

    /** Типы настроек: класс → название. */
    public const TYPES = [
        SchedulingRule::class => 'Правила генератора',
        RuleProfile::class => 'Профили правил',
        DisciplineRule::class => 'Ограничения дисциплин',
        SystemSetting::class => 'Настройки системы',
        Teacher::class => 'Преподаватели (график, лимиты, пожелания)',
        Group::class => 'Группы (смена, дни и пары)',
        TeacherBuilding::class => 'Корпуса преподавателей',
        TeacherRoom::class => 'Аудитории преподавателей',
        Room::class => 'Аудитории',
        BellSchedule::class => 'Звонки',
        BellProfile::class => 'Расписания звонков',
        Holiday::class => 'Праздники',
        CalendarDay::class => 'Календарь (переносы, особые дни)',
    ];

    public function updatingType(): void
    {
        $this->resetPage();
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function revert(int $id, SettingsJournalService $service): void
    {
        $this->notice = $this->error = null;
        try {
            $this->notice = $service->revert(SettingsChange::findOrFail($id));
        } catch (\RuntimeException $e) {
            $this->error = $e->getMessage();
        }
    }

    public function render()
    {
        $changes = SettingsChange::with('user:id,name')
            ->when($this->type !== '', fn ($q) => $q->where('model', $this->type))
            ->when(trim($this->search) !== '', fn ($q) => $q->where('label', 'like', '%'.trim($this->search).'%'))
            ->latest('id')->paginate(30);

        return view('livewire.admin.settings-journal', ['changes' => $changes, 'types' => self::TYPES]);
    }

    /** Значение поля для показа (JSON — кратко). */
    public static function show(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        if (is_bool($value)) {
            return $value ? 'да' : 'нет';
        }
        if (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        $value = (string) $value;
        if (str_starts_with($value, '{') || str_starts_with($value, '[')) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                $value = json_encode($decoded, JSON_UNESCAPED_UNICODE);
            }
        }

        return mb_strlen($value) > 160 ? mb_substr($value, 0, 160).'…' : $value;
    }
}
