<?php

declare(strict_types=1);

namespace App\Http\Livewire\Admin;

use App\Models\Building;
use App\Models\Department;
use App\Models\Group;
use App\Models\RuleProfile;
use App\Models\SchedulingRule;
use App\Models\SystemSetting;
use App\Services\Schedule\SchedulingRuleResolver;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.app')]
class SchedulingRules extends Component
{
    /** Уровень: global | department | course | group */
    public string $scope = 'global';

    /** Поиск по названию и описанию правила. */
    public string $search = '';

    /** Название нового профиля правил. */
    public string $profileName = '';

    public string $profileDescription = '';

    public ?int $scopeId = null;

    /** @var array<string, array{is_enabled: bool, severity: ?string, params: array<string, mixed>, overridden: bool}> */
    public array $rows = [];

    public function mount(): void
    {
        $this->loadRules();
    }

    public function updatedScope(): void
    {
        // При переходе на глобальный уровень сбрасываем выбор курса/группы.
        if ($this->scope === 'global') {
            $this->scopeId = null;
        } elseif ($this->scope === 'course') {
            $this->scopeId = 1;
        } elseif ($this->scope === 'department') {
            $this->scopeId = Department::orderBy('name')->value('id');
        } else {
            $this->scopeId = Group::where('is_active', true)->orderBy('name')->value('id');
        }
        $this->loadRules();
    }

    public function updatedScopeId(): void
    {
        $this->scopeId = $this->scopeId !== null ? (int) $this->scopeId : null;
        $this->loadRules();
    }

    public function loadRules(): void
    {
        $this->rows = [];

        foreach (SchedulingRuleResolver::DEFAULTS as $key => $def) {
            $row = SchedulingRule::where('key', $key)
                ->where('scope', $this->scope)
                ->where('scope_id', $this->scopeId)
                ->first();

            $params = ($row && is_array($row->params)) ? $row->params : $def['params'];

            $paramView = [];
            foreach ($def['params'] as $pName => $pDefault) {
                $value = $params[$pName] ?? $pDefault;
                if (is_array($pDefault)) {
                    // Дни недели редактируются чекбоксами — храним как массив чисел.
                    $paramView[$pName] = $this->checkboxKind($key, $pName) !== null
                        ? array_values(array_map(fn ($v) => is_numeric($v) ? (int) $v : (string) $v, (array) $value))
                        : implode(', ', (array) $value);
                } else {
                    $paramView[$pName] = $value;
                }
            }

            $this->rows[$key] = [
                'is_enabled' => $row ? (bool) $row->is_enabled : $def['is_enabled'],
                'severity' => $row ? $row->severity : $def['severity'],
                'params' => $paramView,
                'overridden' => (bool) $row,
                'changed' => $this->differsFromDefault($key, $row),
            ];
        }
    }

    public function saveRule(string $key): void
    {
        $def = SchedulingRuleResolver::DEFAULTS[$key] ?? null;
        if (! $def) {
            return;
        }

        $params = [];
        foreach ($def['params'] as $pName => $pDefault) {
            $raw = $this->rows[$key]['params'][$pName] ?? $pDefault;

            if (is_array($pDefault)) {
                // $raw может быть уже массивом (чекбоксы дней) или строкой «через запятую».
                $parts = is_array($raw)
                    ? array_values($raw)
                    : array_values(array_filter(
                        array_map('trim', explode(',', (string) $raw)),
                        fn ($v) => $v !== '',
                    ));
                $intArray = ! empty($pDefault) && is_int($pDefault[array_key_first($pDefault)]);
                $params[$pName] = $intArray
                    ? array_values(array_unique(array_map('intval', $parts)))
                    : array_map('strval', $parts);
            } elseif (is_bool($pDefault)) {
                $params[$pName] = (bool) $raw;
            } elseif (is_int($pDefault)) {
                $params[$pName] = (int) $raw;
            } else {
                $params[$pName] = (string) $raw;
            }
        }

        SchedulingRule::updateOrCreate(
            ['key' => $key, 'scope' => $this->scope, 'scope_id' => $this->scopeId],
            [
                'is_enabled' => (bool) ($this->rows[$key]['is_enabled'] ?? true),
                'severity' => $this->isConstraint($key) ? ($this->rows[$key]['severity'] ?? 'soft') : null,
                'params' => $params,
            ],
        );

        $this->loadRules();
        session()->flash('message', 'Правило сохранено');
    }

    /**
     * Удалить переопределение на текущем уровне (значение вернётся к менее специфичному).
     * На глобальном уровне удаление запрещено — это база.
     */
    public function resetRule(string $key): void
    {
        if ($this->scope === 'global') {
            return;
        }

        SchedulingRule::where('key', $key)
            ->where('scope', $this->scope)
            ->where('scope_id', $this->scopeId)
            ->delete();

        $this->loadRules();
        session()->flash('message', 'Переопределение сброшено');
    }

    /** Значение на этом уровне отличается от заводского (по умолчанию в программе). */
    private function differsFromDefault(string $key, ?SchedulingRule $row): bool
    {
        if (! $row) {
            return false;
        }
        $def = SchedulingRuleResolver::DEFAULTS[$key];
        if ((bool) $row->is_enabled !== (bool) $def['is_enabled'] || ($def['severity'] !== null && $row->severity !== $def['severity'])) {
            return true;
        }
        foreach ($def['params'] as $name => $default) {
            $value = $row->params[$name] ?? $default;
            if (is_array($default)) {
                $a = array_map('strval', (array) $value);
                $b = array_map('strval', $default);
                sort($a);
                sort($b);
                if ($a !== $b) {
                    return true;
                }
            } elseif ((string) (is_bool($value) ? (int) $value : $value) !== (string) (is_bool($default) ? (int) $default : $default)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Профиль правил: снимок всех текущих правил (всех уровней) под названием. Выбирается в окне
     * генерации — генерация идёт строго по нему, а правила на этой странице не меняются.
     */
    public function saveProfile(): void
    {
        $this->validate(['profileName' => 'required|string|max:80', 'profileDescription' => 'nullable|string|max:250'], [], ['profileName' => 'название профиля']);
        $rules = SchedulingRule::orderBy('id')->get()->map(fn (SchedulingRule $r) => [
            'key' => $r->key, 'scope' => $r->scope, 'scope_id' => $r->scope_id,
            'is_enabled' => (bool) $r->is_enabled, 'severity' => $r->severity, 'params' => $r->params ?? [],
        ])->values()->all();
        $profile = RuleProfile::where('name', trim($this->profileName))->first() ?? new RuleProfile(['name' => trim($this->profileName)]);
        $profile->fill(['description' => trim($this->profileDescription) ?: null, 'rules' => $rules, 'created_by' => auth()->id()])->save();
        $this->profileName = '';
        $this->profileDescription = '';
        session()->flash('message', "Профиль «{$profile->name}» сохранён: правил — ".count($rules));
    }

    /** Сделать правила профиля основными (текущие правила заменяются; в журнале можно откатить). */
    public function applyProfile(int $id): void
    {
        $profile = RuleProfile::findOrFail($id);
        DB::transaction(function () use ($profile): void {
            SchedulingRule::query()->get()->each->delete();
            foreach ($profile->rules ?? [] as $r) {
                if (! isset(SchedulingRuleResolver::DEFAULTS[$r['key'] ?? ''])) {
                    continue;
                }
                SchedulingRule::create([
                    'key' => $r['key'], 'scope' => $r['scope'] ?? 'global', 'scope_id' => $r['scope_id'] ?? null,
                    'is_enabled' => (bool) ($r['is_enabled'] ?? true), 'severity' => $r['severity'] ?? null, 'params' => $r['params'] ?? [],
                ]);
            }
        });
        $this->loadRules();
        session()->flash('message', "Правила профиля «{$profile->name}» стали основными");
    }

    public function deleteProfile(int $id): void
    {
        $profile = RuleProfile::find($id);
        $profile?->delete();
        session()->flash('message', $profile ? "Профиль «{$profile->name}» удалён" : 'Профиль не найден');
    }

    public function isConstraint(string $key): bool
    {
        return (SchedulingRuleResolver::DEFAULTS[$key]['severity'] ?? null) !== null;
    }

    /** Параметр «дни недели», который редактируется чекбоксами Пн–Вс. */
    public function isDayCheckboxParam(string $key, string $pName): bool
    {
        return $key === 'min_lessons_check_weekdays' && $pName === 'days';
    }

    /**
     * Списки, которые редактируются галочками: дни недели, пары, курсы, корпуса.
     *
     * @return 'days'|'pairs'|'courses'|'buildings'|null
     */
    public function checkboxKind(string $key, string $pName): ?string
    {
        return match (true) {
            $key === 'min_lessons_check_weekdays' && $pName === 'days',
            $key === 'sport_complex_day' && $pName === 'weekdays' => 'days',
            $key === 'sport_complex_day' && in_array($pName, ['shift1_pairs', 'shift2_pairs'], true),
            $key === 'default_slots' => 'pairs',
            $key === 'group_home_room' && $pName === 'courses' => 'courses',
            $key === 'sport_complex_day' && $pName === 'companion_buildings',
            $key === 'teacher_building_transfer' && $pName === 'buildings' => 'buildings',
            default => null,
        };
    }

    /**
     * Диапазон пар по каждому курсу в каждый день недели —
     * берётся из «Настроек системы» (номера пар по курсам и дням).
     * Для каждого дня/курса возвращается «с какой по какую пару» (from–to) и их число.
     *
     * @return array<int, array<int, array{from: int, to: int, count: int}>> [деньНедели => [курс => диапазон]]
     */
    private function pairsPerDayByCourse(): array
    {
        $result = [];
        for ($day = 1; $day <= 7; $day++) {
            $result[$day] = [];
        }

        for ($course = 1; $course <= 4; $course++) {
            $raw = SystemSetting::where('key', 'lesson_numbers_course_'.$course)->value('value');
            $decoded = $raw ? json_decode($raw, true) : [];

            for ($day = 1; $day <= 7; $day++) {
                $slots = is_array($decoded) && isset($decoded[$day]) && is_array($decoded[$day])
                    ? array_map('intval', $decoded[$day])
                    : [];

                $result[$day][$course] = $slots === []
                    ? ['from' => 0, 'to' => 0, 'count' => 0]
                    : ['from' => min($slots), 'to' => max($slots), 'count' => count($slots)];
            }
        }

        return $result;
    }

    public function render()
    {
        $constraintKeys = [];
        $paramKeys = [];
        foreach (SchedulingRuleResolver::DEFAULTS as $key => $def) {
            // Скрытые правила управляются в другом месте (например, слоты пар — в «Настройках системы»).
            if (in_array($key, self::HIDDEN_KEYS, true)) {
                continue;
            }
            $needle = mb_strtolower(trim($this->search));
            if ($needle !== '' && ! str_contains(mb_strtolower(($this->labels()[$key] ?? $key).' '.(self::DESCRIPTIONS[$key] ?? '')), $needle)) {
                continue;
            }
            if ($def['severity'] !== null) {
                $constraintKeys[] = $key;
            } else {
                $paramKeys[] = $key;
            }
        }

        return view('livewire.admin.scheduling-rules', [
            'constraintKeys' => $constraintKeys,
            'paramKeys' => $paramKeys,
            'labels' => $this->labels(),
            'descriptions' => self::DESCRIPTIONS,
            'paramLabels' => self::PARAM_LABELS,
            'guide' => $this->buildGuide($constraintKeys, $paramKeys),
            'groups' => Group::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'dayLabels' => [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'],
            'dayPairs' => $this->pairsPerDayByCourse(),
            'departments' => Department::orderBy('name')->get(['id', 'name']),
            'buildings' => Building::orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'short_name']),
            'profiles' => RuleProfile::orderBy('name')->get(),
            'checkOnly' => self::CHECK_ONLY,
            'changedCount' => collect($this->rows)->filter(fn ($r) => $r['changed'])->count(),
        ]);
    }

    /** @return array<string, string> */
    private function labels(): array
    {
        return self::LABELS;
    }

    /**
     * Собирает структуру для блока «Подробная инструкция»:
     * по каждому видимому правилу — что это, как заполнять и пояснения к полям.
     *
     * @return array{constraints: array<int, array>, params: array<int, array>}
     */
    private function buildGuide(array $constraintKeys, array $paramKeys): array
    {
        $map = fn (array $keys) => array_map(fn ($key) => [
            'title' => $this->labels()[$key] ?? $key,
            'what' => self::DESCRIPTIONS[$key] ?? '',
            'how' => self::GUIDE[$key]['how'] ?? '',
            'fields' => self::GUIDE[$key]['fields'] ?? [],
        ], $keys);

        return [
            'constraints' => $map($constraintKeys),
            'params' => $map($paramKeys),
        ];
    }

    /**
     * Правила, которые не показываем в этом интерфейсе, чтобы не дублировать другие экраны.
     * «Слоты по умолчанию» задаются в «Настройках системы» (номера пар по курсам и дням);
     * здесь это лишь внутренний fallback генератора.
     */
    public const HIDDEN_KEYS = ['default_slots'];

    /**
     * Ограничения, которые генератор соблюдает всегда (встроено в расстановку), — их «Включено» и
     * строгость влияют только на проверку и подсветку ошибок.
     */
    public const CHECK_ONLY = [
        'group_no_windows', 'teacher_no_windows', 'one_building_per_day_group', 'one_building_per_day_teacher',
        'teacher_discipline_match', 'room_type_match', 'teacher_min_lessons', 'group_weekly_overload',
        'teacher_weekly_overload', 'pe_grouping',
    ];

    /** Человекочитаемые подписи правил. */
    public const LABELS = [
        'pairs_per_day' => 'Пар в день (базовое/максимум)',
        'default_slots' => 'Слоты по умолчанию (1-я/2-я смена)',
        'discipline_ranking' => 'Веса выбора дисциплины',
        'lesson_type_order' => 'Порядок типов занятий',
        'pe_block' => 'Блок физкультуры',
        'building_rotation' => 'Распределение корпусов',
        'min_lessons_check_weekdays' => 'Дни с обязательной проверкой минимума пар',
        'sport_complex_day' => 'Выезд в спорткомплекс',
        'distance_fallback' => 'День «д/о», если нет аудиторий',
        'teacher_min_college_pairs' => 'Минимум очных пар у преподавателя в день',
        'teacher_building_transfer' => 'Переезд преподавателя между корпусами в обед',
        'group_home_room' => 'Один кабинет на весь день (младшие курсы)',
        'group_no_windows' => 'Без окон у группы',
        'teacher_no_windows' => 'Без окон у преподавателя',
        'one_building_per_day_group' => 'Один корпус в день (группа)',
        'one_building_per_day_teacher' => 'Один корпус в день (преподаватель)',
        'teacher_discipline_match' => 'Преподаватель привязан к дисциплине',
        'room_type_match' => 'Профиль аудитории',
        'room_capacity' => 'Вместимость аудитории',
        'group_min_lessons' => 'Минимум пар у группы',
        'teacher_min_lessons' => 'Минимум пар у преподавателя',
        'group_weekly_overload' => 'Недельная перегрузка группы',
        'teacher_weekly_overload' => 'Недельная перегрузка преподавателя',
        'pe_grouping' => 'Физкультура сдвоена',
        'discipline_rules' => 'Ограничения из карточек дисциплин',
        'teacher_preferences' => 'Пожелания преподавателей',
    ];

    /** Пояснения к правилам простым языком. */
    public const DESCRIPTIONS = [
        'pairs_per_day' => 'Сколько пар в день генератор ставит группе.',
        'default_slots' => 'Какие номера пар доступны, если для дня недели они не заданы отдельно.',
        'discipline_ranking' => 'Как генератор выбирает, какую дисциплину поставить следующей.',
        'lesson_type_order' => 'В каком порядке расходуются часы по типам занятий.',
        'pe_block' => 'Как ставится физкультура обычным группам (без выезда в спорткомплекс).',
        'building_rotation' => 'Как выбирается корпус, если у группы их несколько.',
        'min_lessons_check_weekdays' => 'В какие дни недели проверять минимальное число пар (обычно будни; короткую субботу можно не отмечать).',
        'sport_complex_day' => 'Физкультура в спорткомплексе: на какие пары ехать и в каком корпусе учиться в этот день.',
        'distance_fallback' => 'Если в корпусе группы не хватает аудиторий на полный день, весь день группы ставится дистанционно («д/о»). Очные пары и «д/о» в одном дне не смешиваются — ни у группы, ни у преподавателя. Не касается физкультуры, практики и экзаменов.',
        'group_home_room' => 'Группы указанных курсов (по умолчанию 1 курс) весь день сидят в одном кабинете. Кроме физкультуры, «д/о» и второй подгруппы.',
        'teacher_building_transfer' => 'Преподаватель может в один день работать в двух корпусах (по умолчанию Титова и Нестерова), если переезжает в обед: до обеда (пары 1..after_pair) один корпус, после — другой. Например, Титова 1–2, Нестерова 3–4.',
        'teacher_min_college_pairs' => 'Преподаватель не едет в колледж ради одной пары: очных пар в день не меньше указанного числа. Одиночные очные пары после генерации убираются (пары «д/о» не считаются).',
        'group_no_windows' => 'Запрещает «окна» — свободные пары между занятиями у группы.',
        'teacher_no_windows' => 'Запрещает «окна» между парами у преподавателя.',
        'one_building_per_day_group' => 'Группа за один день учится только в одном корпусе.',
        'one_building_per_day_teacher' => 'Преподаватель за один день ведёт пары только в одном корпусе.',
        'teacher_discipline_match' => 'Преподаватель может вести только закреплённые за ним дисциплины.',
        'room_type_match' => 'Аудитория должна соответствовать требуемому типу дисциплины (например, «Информатика» — только компьютерный класс).',
        'room_capacity' => 'Аудитория должна вмещать всех студентов группы.',
        'group_min_lessons' => 'Сколько минимум пар должно быть у группы в учебный день.',
        'teacher_min_lessons' => 'Сколько минимум пар должно быть у преподавателя в рабочий день.',
        'group_weekly_overload' => 'Предел недельной нагрузки группы в часах.',
        'teacher_weekly_overload' => 'Предел недельной нагрузки преподавателя (если у него не задан личный лимит).',
        'pe_grouping' => 'Физкультура должна стоять сдвоенным блоком, не разрываясь другими парами.',
        'discipline_rules' => 'Учитывать «Ограничения дисциплин» (Управление → Ограничения дисциплин): разрешённые дни и пары, «не больше N в день», «только сдвоенной», тип аудитории. «Ошибка» — генератор не нарушает, «Предупреждение» — только подсветка в проверке.',
        'teacher_preferences' => 'Учитывать пожелания из карточек преподавателей (нежелательные пары, желательный свободный день). Это не запрет: генератор старается их соблюдать, чем выше «Штраф» — тем сильнее.',
    ];

    /** Подписи отдельных полей-параметров. */
    public const PARAM_LABELS = [
        'base' => 'Базовое число пар',
        'max' => 'Максимум пар',
        'shift1' => 'Пары 1-й смены',
        'shift2' => 'Пары 2-й смены',
        'low_hours_threshold' => 'Порог «малочасовой», ч',
        'low_hours_boost' => 'Приоритет малочасовым',
        'repeat_week_penalty' => 'Штраф за повтор в неделю',
        'max_per_week' => 'Максимум раз в неделю',
        'min_days_gap' => 'Минимум дней между занятиями',
        'recent_gap_penalty' => 'Штраф за частый повтор',
        'top_n_random' => 'Случайный выбор из топ-N',
        'order' => 'Порядок (через запятую)',
        'doubled' => 'Сдвоенная пара',
        'max_start_slot' => 'Не позже пары №',
        'strategy' => 'Стратегия',
        'days' => 'Дни проверки (1=Пн … 7=Вс)',
        'min' => 'Минимум пар',
        'max_hours' => 'Максимум часов в неделю',
        'teacher_day_bonus' => 'Бонус «преподаватель уже в колледже»',
        'companion_buildings' => 'Корпуса рядом со спорткомплексом (через запятую)',
        'shift1_pairs' => 'Пары физкультуры 1-й смены',
        'shift2_pairs' => 'Пары физкультуры 2-й смены',
        'max_groups_per_teacher_slot' => 'Групп у преподавателя на одну пару (через неделю)',
        'weekdays' => 'Дни выезда (1=Пн … 6=Сб)',
        'pe_first' => 'Сначала физкультура',
        'max_pair' => 'Физкультура не позже пары №',
        'courses' => 'Курсы',
        'after_pair' => 'Переезд после пары №',
        'buildings' => 'Корпуса',
        'penalty' => 'Штраф за нарушение пожелания',
    ];

    /**
     * Подробная инструкция по каждому правилу: как заполнять (how) и пояснения к полям (fields).
     *
     * @var array<string, array{how: string, fields?: array<string, string>}>
     */
    public const GUIDE = [
        // ── Ограничения ──────────────────────────────────────────────
        'group_no_windows' => [
            'how' => 'Оставьте «Включено» и «Ошибка», если у студентов не должно быть свободных пар между занятиями. Если в колледже окна допустимы — снимите галочку «Включено».',
        ],
        'teacher_no_windows' => [
            'how' => 'Обычно ставят «Предупреждение»: генератор старается избегать окон у преподавателя, но не считает их грубой ошибкой. Чтобы запретить строго — выберите «Ошибка».',
        ],
        'one_building_per_day_group' => [
            'how' => 'Включите, если корпуса далеко друг от друга и группе нельзя переезжать в течение дня. Если корпус один или переезды допустимы — можно выключить.',
        ],
        'one_building_per_day_teacher' => [
            'how' => 'То же для преподавателя: запрещает вести пары в один день в разных корпусах. Включайте при удалённых корпусах.',
        ],
        'teacher_discipline_match' => [
            'how' => 'Рекомендуется всегда держать «Включено» + «Ошибка»: преподавателю нельзя ставить дисциплину, которая за ним не закреплена.',
        ],
        'room_type_match' => [
            'how' => 'Держите «Включено» + «Ошибка», если дисциплины с заданным профилем аудитории обязаны идти строго в кабинетах этого типа. Правило действует только для дисциплин, у которых в учебном плане указан требуемый тип аудитории.',
        ],
        'room_capacity' => [
            'how' => '«Ошибка» — если аудитория обязана вмещать всю группу. «Предупреждение» — если небольшое превышение вместимости допустимо.',
        ],
        'group_min_lessons' => [
            'how' => 'Укажите минимально допустимое число пар у группы в учебный день. Дни-исключения (например суббота) настраиваются в правиле «Дни без проверки минимума пар».',
            'fields' => ['min' => 'Сколько минимум пар должно быть в день. Обычно 3.'],
        ],
        'teacher_min_lessons' => [
            'how' => 'Минимальное число пар у преподавателя в рабочий день, чтобы он не приходил ради одной пары.',
            'fields' => ['min' => 'Минимум пар в день у преподавателя. Обычно 2.'],
        ],
        'group_weekly_overload' => [
            'how' => 'Предел недельной нагрузки группы. Если пар окажется больше — появится предупреждение о перегрузке.',
            'fields' => ['max_hours' => 'Максимум учебных часов в неделю. Обычно 36.'],
        ],
        'teacher_weekly_overload' => [
            'how' => 'Предел недельной нагрузки преподавателя. Применяется, только если у самого преподавателя не задан личный лимит часов в его карточке.',
            'fields' => ['max_hours' => 'Максимум часов в неделю по умолчанию. Обычно 36.'],
        ],
        'pe_grouping' => [
            'how' => 'Включите, если физкультуру ставят сдвоенным блоком (две пары подряд) и её нельзя разрывать другими занятиями.',
        ],

        // ── Параметры ────────────────────────────────────────────────
        'pairs_per_day' => [
            'how' => 'Задаёт, сколько пар в день генератор ставит группе. Недельная нагрузка распределяется по дням так, чтобы уложиться между базовым и максимальным числом.',
            'fields' => [
                'base' => 'Сколько пар ставить в обычный день. Обычно 3.',
                'max' => 'Потолок: больше этого числа пар в день не поставят. Обычно 5.',
            ],
        ],
        'discipline_ranking' => [
            'how' => 'Тонкая настройка того, как генератор выбирает следующую дисциплину. Менять стоит только если расписание получается несбалансированным — в обычной работе можно оставить значения по умолчанию.',
            'fields' => [
                'low_hours_threshold' => 'Если у дисциплины остаётся меньше или столько часов — её ставят в первую очередь, чтобы успеть выдать. Обычно 10.',
                'low_hours_boost' => 'Насколько сильно поднимать в приоритете «малочасовые». Большое число = ставить почти всегда первыми.',
                'repeat_week_penalty' => 'Штраф за повторную постановку дисциплины на той же неделе — чтобы она не шла слишком часто.',
                'max_per_week' => 'Ориентир, сколько раз в неделю ставить дисциплину.',
                'min_days_gap' => 'Желательный перерыв в днях между занятиями по одной дисциплине. Обычно 2.',
                'recent_gap_penalty' => 'Штраф, если дисциплину ставили совсем недавно (меньше указанного перерыва).',
                'top_n_random' => 'Из скольких лучших дисциплин выбирать случайно, чтобы расписание не было одинаковым каждый раз. Обычно 3.',
                'teacher_day_bonus' => 'Насколько охотнее ставить дисциплину, если её преподаватель в этот день уже ведёт пары (меньше выходов ради одной пары). 0 — выключить. Обычно 8.',
            ],
        ],
        'lesson_type_order' => [
            'how' => 'Порядок, в котором расходуются часы по типам занятий. Указывается кодами через запятую: lecture (лекция), practice (практика), lab (лабораторная).',
            'fields' => ['order' => 'Например: lecture, practice, lab — сначала лекции, потом практики, потом лабораторные.'],
        ],
        'pe_block' => [
            'how' => 'Как ставится физкультура обычным группам (которые не выезжают в спорткомплекс).',
            'fields' => [
                'doubled' => 'Ставить физкультуру сдвоенным блоком (две пары подряд). Снимите галочку для одиночных занятий.',
                'max_per_week' => 'Сколько блоков физкультуры в неделю. Обычно 1.',
                'max_start_slot' => 'До какой пары можно начинать физкультуру (чтобы она была ближе к началу дня). Обычно 3.',
            ],
        ],
        'building_rotation' => [
            'how' => 'Как выбрать корпус, если у группы их несколько.',
            'fields' => ['strategy' => '«Чередовать по дням недели» — в разные дни разные корпуса; «Только основной корпус» — всегда первый (основной) корпус группы.'],
        ],
        'sport_complex_day' => [
            'how' => 'День выезда группы на физкультуру задаётся в «Настройках системы → Расписание спорткомплекса» (кнопка «Распределить автоматически» или вручную). Физкультура идёт по графику семестра — сдвоенная пара примерно через неделю.',
            'fields' => [
                'companion_buildings' => 'В день выезда остальные пары группы ставятся только в этих корпусах (например: Нестерова). Пусто — без ограничения.',
                'shift1_pairs' => 'На какие пары едет группа 1-й смены. Обычно 1, 2.',
                'shift2_pairs' => 'На какие пары едет группа 2-й смены. Обычно 3, 4.',
                'max_groups_per_teacher_slot' => 'Сколько групп одного преподавателя физкультуры можно поставить на один и тот же день и пары при автораспределении (они чередуются по неделям). Обычно 2.',
                'weekdays' => 'В какие дни недели возможна физкультура. Обычно 1, 2, 3, 4, 5 (в субботу физкультуры нет).',
                'pe_first' => 'Генератор сначала расставляет выезды в спорткомплекс всем группам (первыми — кто сильнее отстаёт по физкультуре; при равенстве группы чередуются по неделям), а остальные пары — вокруг них. Так преподаватели физкультуры не «заканчиваются» на первых группах.',
            ],
        ],
        'discipline_rules' => [
            'how' => 'Сами ограничения задаются на странице «Ограничения дисциплин». Здесь — включить/выключить их учёт и выбрать строгость. Можно выключить для отдельного курса, отделения или группы.',
        ],
        'teacher_preferences' => [
            'how' => 'Пожелания задаются в карточке преподавателя (блок «Пожелания»): какие пары по дням нежелательны, какой день хорошо бы оставить свободным и насколько это важно (вес 1–3).',
            'fields' => ['penalty' => 'Насколько сильно генератор избегает нежелательных пар. 0 — не учитывать; 400 — заметно; 1000+ — почти как запрет.'],
        ],
        'min_lessons_check_weekdays' => [
            'how' => 'Отметьте галочкой дни, в которые НУЖНО проверять минимальное число пар (обычно будни). Снимите галочку с дня, где минимум не важен (например, короткая суббота). Под каждым днём показано, с какой по какую пару положено по курсам (1/2/3/4) согласно «Настройкам системы».',
        ],
    ];
}
