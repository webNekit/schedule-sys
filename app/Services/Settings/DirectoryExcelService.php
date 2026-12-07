<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Models\Building;
use App\Models\DisciplineRule;
use App\Models\Group;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Teacher;
use App\Models\TeacherBuilding;
use App\Models\TeacherRoom;
use App\Services\Teachers\TeacherBuildingService;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Справочники в Excel: выгрузить → поправить в Excel → загрузить → посмотреть, что изменится →
 * применить. Листы: «Преподаватели» (график, лимиты, корпуса, аудитории, пожелания), «Группы»
 * (смена, студенты, свои дни и пары), «Аудитории» (тип, вместимость, активна), «Ограничения
 * дисциплин». Строки ищутся по ID (дисциплины — по названию); серые колонки только для чтения.
 */
class DirectoryExcelService
{
    private const DAYS = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'];

    /** Колонки листов: [заголовок, поле, только чтение]. */
    private const SHEETS = [
        'Преподаватели' => [
            ['ID', 'id', true], ['ФИО', 'fio', true], ['Отделение', 'department', true],
            ['Рабочие дни', 'working_days', false], ['Пары по дням', 'working_lesson_numbers', false],
            ['Макс. пар в день', 'max_lessons_per_day', false], ['Макс. часов в неделю', 'max_hours_per_week', false],
            ['Корпуса (* — основной)', 'buildings', false], ['Предпочитаемые аудитории', 'pref_rooms', false], ['Возможные аудитории', 'can_rooms', false],
            ['Нежелательные пары', 'avoid', false], ['Свободный день', 'free_day', false], ['Важность пожеланий (1–3)', 'weight', false],
        ],
        'Группы' => [
            ['ID', 'id', true], ['Группа', 'name', true], ['Курс', 'course', true],
            ['Смена', 'shift', false], ['Студентов', 'students_count', false],
            ['Свои пары по дням (пусто — как у курса)', 'lesson_numbers', false],
        ],
        'Аудитории' => [
            ['ID', 'id', true], ['Корпус', 'building', true], ['Номер', 'number', true],
            ['Название', 'name', false], ['Тип', 'type', false], ['Вместимость', 'capacity', false], ['Активна (да/нет)', 'is_active', false],
        ],
        'Ограничения дисциплин' => [
            ['Дисциплина', 'title', false], ['Дни', 'allowed_days', false], ['Пары', 'allowed_pairs', false],
            ['Не больше в день', 'max_per_day', false], ['Только сдвоенной (да/нет)', 'only_double', false],
            ['Тип аудитории', 'room_type', false], ['Комментарий', 'note', false],
        ],
    ];

    public function __construct(private TeacherBuildingService $buildings) {}

    /** Выгрузить справочники в файл; возвращает путь. */
    public function export(): string
    {
        $book = new Spreadsheet;
        $book->removeSheetByIndex(0);
        $info = $book->createSheet();
        $info->setTitle('Как заполнять');
        $help = [
            'Справочники колледжа. Меняйте белые колонки, серые — только для чтения. Строки не удаляйте и ID не меняйте.',
            'Дни: «Пн, Вт, Ср» (или 1,2,3). Пусто — без ограничений / как у курса.',
            'Пары по дням: «Пн:1-4; Вт:1-4; Ср:2,3,4». Пусто — без ограничений / как у курса.',
            'Корпуса: «Титова*, Нестерова» — звёздочка отмечает основной.',
            'Аудитории: «Титова: 101, Титова: 102» — корпус и номер через двоеточие.',
            'Нежелательные пары: «Пн:1; Пт:5,6». Свободный день: «Пт». Важность: 1 — по возможности, 3 — очень важно.',
            'Да/нет: «да» или «нет».',
            'После загрузки программа покажет все изменения — применяются только после подтверждения. Всё попадает в «Журнал настроек» (можно откатить).',
        ];
        foreach ($help as $i => $line) {
            $info->setCellValue('A'.($i + 1), $line);
        }
        $info->getColumnDimension('A')->setWidth(120);

        foreach (self::SHEETS as $title => $columns) {
            $sheet = $book->createSheet();
            $sheet->setTitle($title);
            foreach ($columns as $c => [$header, , $readonly]) {
                $cell = $sheet->getCell([$c + 1, 1]);
                $cell->setValue($header);
                $sheet->getStyle([$c + 1, 1])->getFont()->setBold(true);
                $sheet->getColumnDimensionByColumn($c + 1)->setWidth(max(12, mb_strlen($header) + 4));
            }
            $r = 2;
            foreach ($this->rows($title) as $row) {
                foreach ($columns as $c => [, $field]) {
                    $sheet->getCell([$c + 1, $r])->setValueExplicit((string) ($row[$field] ?? ''), DataType::TYPE_STRING);
                }
                $r++;
            }
            foreach ($columns as $c => [, , $readonly]) {
                if ($readonly && $r > 2) {
                    $sheet->getStyle([$c + 1, 2, $c + 1, $r - 1])->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E5E7EB');
                }
            }
            $sheet->freezePane('A2');
        }
        $book->setActiveSheetIndex(1);
        $path = storage_path('app/справочники-'.now()->format('Y-m-d_His').'.xlsx');
        (new Xlsx($book))->save($path);

        return $path;
    }

    /**
     * Что изменится, если загрузить файл.
     *
     * @return array{sheets: array<string, array{changes: array<int, array{key: string, label: string, fields: array<string, array{0: string, 1: string}>, values: array<string, string>}>, errors: array<int, string>}>, total: int}
     */
    public function preview(string $path): array
    {
        $book = IOFactory::load($path);
        $result = ['sheets' => [], 'total' => 0];
        foreach (self::SHEETS as $title => $columns) {
            $sheet = $book->getSheetByName($title);
            if (! $sheet) {
                continue;
            }
            $current = collect($this->rows($title))->keyBy(fn ($row) => $this->rowKey($title, $row));
            $changes = [];
            $errors = [];
            foreach ($this->readSheet($sheet, $columns) as $line => $values) {
                $key = $this->rowKey($title, $values);
                if ($key === '') {
                    continue;
                }
                $existing = $current[$key] ?? null;
                if (! $existing && $title !== 'Ограничения дисциплин') {
                    $errors[] = "Строка {$line}: не найдено (ID {$values['id']})";

                    continue;
                }
                $fields = [];
                foreach ($columns as [$header, $field, $readonly]) {
                    if ($readonly) {
                        continue;
                    }
                    $old = (string) ($existing[$field] ?? '');
                    $new = $this->normalize($field, (string) ($values[$field] ?? ''));
                    if ($new === null) {
                        $errors[] = "Строка {$line}, «{$header}»: не понял «{$values[$field]}»";

                        continue;
                    }
                    if ($new !== $this->normalize($field, $old)) {
                        $fields[$field] = [$old, $new];
                    }
                }
                if ($fields) {
                    $changes[] = ['key' => $key, 'label' => (string) ($existing['fio'] ?? $existing['name'] ?? $existing['title'] ?? ($existing ? ($existing['building'] ?? '').' '.($existing['number'] ?? '') : $values['title'] ?? $key)), 'fields' => $fields,
                        'values' => array_map(fn ($f) => $f[1], $fields), 'headers' => collect($columns)->mapWithKeys(fn ($c) => [$c[1] => $c[0]])->only(array_keys($fields))->all()];
                }
            }
            $result['sheets'][$title] = ['changes' => $changes, 'errors' => $errors];
            $result['total'] += count($changes);
        }

        return $result;
    }

    /**
     * Применить изменения из предпросмотра.
     *
     * @param  array<string, array{changes: array<int, array<string, mixed>>}>  $sheets
     */
    public function apply(array $sheets): int
    {
        $count = 0;
        DB::transaction(function () use ($sheets, &$count): void {
            foreach ($sheets as $title => $sheet) {
                foreach ($sheet['changes'] ?? [] as $change) {
                    $this->applyRow($title, (string) $change['key'], (array) $change['values']);
                    $count++;
                }
            }
        });

        return $count;
    }

    /** @param array<string, string> $v */
    private function applyRow(string $title, string $key, array $v): void
    {
        $has = fn ($f) => array_key_exists($f, $v);
        if ($title === 'Преподаватели') {
            $t = Teacher::findOrFail((int) $key);
            $data = [];
            if ($has('working_days')) {
                $data['working_days'] = $this->parseDays($v['working_days']) ?: null;
            }
            if ($has('working_lesson_numbers')) {
                $data['working_lesson_numbers'] = $this->parsePairsMap($v['working_lesson_numbers']) ?: null;
            }
            foreach (['max_lessons_per_day', 'max_hours_per_week'] as $f) {
                if ($has($f)) {
                    $data[$f] = $v[$f] === '' ? null : (int) $v[$f];
                }
            }
            if ($has('avoid') || $has('free_day') || $has('weight')) {
                $prefs = (array) ($t->preferences ?? []);
                if ($has('avoid')) {
                    $prefs['avoid'] = $this->parsePairsMap($v['avoid']) ?: null;
                }
                if ($has('free_day')) {
                    $prefs['free_day'] = $this->parseDays($v['free_day'])[0] ?? null;
                }
                if ($has('weight')) {
                    $prefs['weight'] = $v['weight'] === '' ? 2 : max(1, min(3, (int) $v['weight']));
                }
                $prefs = array_filter($prefs, fn ($x) => $x !== null);
                $data['preferences'] = (! empty($prefs['avoid']) || ! empty($prefs['free_day'])) ? $prefs : null;
            }
            if ($data) {
                $t->update($data);
            }
            if ($has('buildings')) {
                $wanted = $this->parseBuildings($v['buildings']);
                $current = TeacherBuilding::where('teacher_id', $t->id)->pluck('building_id')->map(fn ($id) => (int) $id)->all();
                foreach (array_diff($current, array_keys($wanted)) as $bid) {
                    $this->buildings->remove([$t->id], $bid);
                }
                foreach ($wanted as $bid => $primary) {
                    $this->buildings->add([$t->id], $bid);
                }
                if ($primary = array_search(true, $wanted, true)) {
                    $this->buildings->makePrimary($t->id, (int) $primary);
                }
            }
            if ($has('pref_rooms') || $has('can_rooms')) {
                $row = $this->rows('Преподаватели', $t->id)[0];
                $pref = $this->parseRooms($has('pref_rooms') ? $v['pref_rooms'] : $row['pref_rooms']);
                $can = $this->parseRooms($has('can_rooms') ? $v['can_rooms'] : $row['can_rooms']);
                $byBuilding = Room::whereIn('id', array_merge($pref, $can, TeacherRoom::where('teacher_id', $t->id)->pluck('room_id')->all()))->pluck('building_id', 'id');
                foreach ($byBuilding->unique()->filter() as $bid) {
                    $this->buildings->setRooms($t->id, (int) $bid,
                        array_values(array_filter($pref, fn ($id) => (int) ($byBuilding[$id] ?? 0) === (int) $bid)),
                        array_values(array_filter($can, fn ($id) => (int) ($byBuilding[$id] ?? 0) === (int) $bid)));
                }
            }
        } elseif ($title === 'Группы') {
            $g = Group::findOrFail((int) $key);
            $data = [];
            if ($has('shift')) {
                $data['shift'] = max(1, min(2, (int) $v['shift']));
            }
            if ($has('students_count')) {
                $data['students_count'] = (int) $v['students_count'];
            }
            if ($has('lesson_numbers')) {
                $map = $this->parsePairsMap($v['lesson_numbers']);
                $data['lesson_numbers'] = $map ?: null;
                $data['working_days'] = $map ? array_keys($map) : null;
            }
            $g->update($data);
        } elseif ($title === 'Аудитории') {
            $room = Room::findOrFail((int) $key);
            $data = [];
            if ($has('name')) {
                $data['name'] = $v['name'] ?: null;
            }
            if ($has('type')) {
                $data['room_type_id'] = $v['type'] === '' ? null : RoomType::where('name', $v['type'])->value('id');
            }
            if ($has('capacity')) {
                $data['capacity'] = $v['capacity'] === '' ? null : (int) $v['capacity'];
            }
            if ($has('is_active')) {
                $data['is_active'] = $this->parseBool($v['is_active']);
            }
            $room->update($data);
        } else {
            $rule = DisciplineRule::with('roomType')->where('name_key', $key)->first();
            $row = $rule ? $this->ruleRow($rule) : ['title' => $v['title'] ?? $key];
            $all = array_merge($row, $v);
            $data = [
                'title' => $all['title'] ?: $key,
                'allowed_days' => $this->parseDays((string) ($all['allowed_days'] ?? '')) ?: null,
                'allowed_pairs' => $this->parseList((string) ($all['allowed_pairs'] ?? '')) ?: null,
                'max_per_day' => ($all['max_per_day'] ?? '') === '' ? null : (int) $all['max_per_day'],
                'only_double' => $this->parseBool((string) ($all['only_double'] ?? '')),
                'room_type_id' => ($all['room_type'] ?? '') === '' ? null : RoomType::where('name', $all['room_type'])->value('id'),
                'note' => ($all['note'] ?? '') ?: null,
            ];
            $empty = ! $data['allowed_days'] && ! $data['allowed_pairs'] && ! $data['max_per_day'] && ! $data['only_double'] && ! $data['room_type_id'];
            if ($empty) {
                $rule?->delete();
            } else {
                DisciplineRule::updateOrCreate(['name_key' => $key], $data);
            }
        }
    }

    /** @return array<int, array<string, string>> */
    private function rows(string $title, ?int $onlyId = null): array
    {
        if ($title === 'Преподаватели') {
            $rooms = Room::with('building:id,name,short_name')->get()->keyBy('id');
            $links = TeacherBuilding::with('building:id,name,short_name')->get()->groupBy('teacher_id');
            $teacherRooms = TeacherRoom::all()->groupBy('teacher_id');

            return Teacher::with('department:id,name,short_name')->where('is_active', true)->when($onlyId, fn ($q) => $q->whereKey($onlyId))
                ->orderBy('last_name')->orderBy('first_name')->get()->map(function (Teacher $t) use ($rooms, $links, $teacherRooms) {
                    $prefs = (array) ($t->preferences ?? []);
                    $roomList = fn (bool $preferred) => ($teacherRooms[$t->id] ?? collect())
                        ->filter(fn ($tr) => ((int) ($tr->priority ?: 1) <= 1) === $preferred && isset($rooms[$tr->room_id]))
                        ->map(fn ($tr) => $this->roomLabel($rooms[$tr->room_id]))->sort()->implode(', ');

                    return [
                        'id' => (string) $t->id,
                        'fio' => trim($t->last_name.' '.$t->first_name.' '.$t->middle_name),
                        'department' => (string) ($t->department?->short_name ?: $t->department?->name),
                        'working_days' => $this->formatDays((array) ($t->working_days ?? [])),
                        'working_lesson_numbers' => $this->formatPairsMap($this->teacherPairsMap($t)),
                        'max_lessons_per_day' => (string) ($t->max_lessons_per_day ?? ''),
                        'max_hours_per_week' => (string) ($t->max_hours_per_week ?? ''),
                        'buildings' => ($links[$t->id] ?? collect())->sortByDesc('is_primary')
                            ->map(fn ($l) => ($l->building?->short_name ?: $l->building?->name).($l->is_primary ? '*' : ''))->implode(', '),
                        'pref_rooms' => $roomList(true),
                        'can_rooms' => $roomList(false),
                        'avoid' => $this->formatPairsMap((array) ($prefs['avoid'] ?? [])),
                        'free_day' => isset($prefs['free_day']) ? (self::DAYS[(int) $prefs['free_day']] ?? '') : '',
                        'weight' => isset($prefs['weight']) ? (string) $prefs['weight'] : '',
                    ];
                })->all();
        }
        if ($title === 'Группы') {
            return Group::where('is_active', true)->orderBy('name')->get()->map(fn (Group $g) => [
                'id' => (string) $g->id, 'name' => (string) $g->name, 'course' => (string) $g->current_course,
                'shift' => (string) $g->shift, 'students_count' => (string) ($g->students_count ?? ''),
                'lesson_numbers' => is_array($g->lesson_numbers) && $g->lesson_numbers ? $this->formatPairsMap($g->lesson_numbers) : '',
            ])->all();
        }
        if ($title === 'Аудитории') {
            return Room::with(['building:id,name,short_name', 'roomType:id,name'])->orderBy('building_id')->orderBy('sort_order')->orderBy('number')->get()->map(fn (Room $r) => [
                'id' => (string) $r->id, 'building' => (string) ($r->building?->short_name ?: $r->building?->name), 'number' => (string) $r->number,
                'name' => (string) ($r->name ?? ''), 'type' => (string) ($r->roomType?->name ?? ''), 'capacity' => (string) ($r->capacity ?? ''),
                'is_active' => $r->is_active ? 'да' : 'нет',
            ])->all();
        }

        return DisciplineRule::with('roomType')->orderBy('title')->get()->map(fn (DisciplineRule $r) => $this->ruleRow($r))->all();
    }

    /** @return array<string, string> */
    private function ruleRow(DisciplineRule $r): array
    {
        return [
            'title' => (string) $r->title, 'allowed_days' => $this->formatDays((array) ($r->allowed_days ?? [])),
            'allowed_pairs' => implode(', ', (array) ($r->allowed_pairs ?? [])), 'max_per_day' => (string) ($r->max_per_day ?? ''),
            'only_double' => $r->only_double ? 'да' : 'нет', 'room_type' => (string) ($r->roomType?->name ?? ''), 'note' => (string) ($r->note ?? ''),
        ];
    }

    /** @param array<string, string> $row */
    private function rowKey(string $title, array $row): string
    {
        return $title === 'Ограничения дисциплин' ? DisciplineRule::keyFor((string) ($row['title'] ?? '')) : trim((string) ($row['id'] ?? ''));
    }

    /**
     * @param  array<int, array{0: string, 1: string, 2: bool}>  $columns
     * @return array<int, array<string, string>>
     */
    private function readSheet(Worksheet $sheet, array $columns): array
    {
        $headers = [];
        foreach ($sheet->getRowIterator(1, 1) as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $headers[trim((string) $cell->getValue())] = $cell->getColumn();
            }
        }
        $rows = [];
        $max = $sheet->getHighestDataRow();
        for ($r = 2; $r <= $max; $r++) {
            $values = [];
            foreach ($columns as [$header, $field]) {
                $col = $headers[$header] ?? null;
                $values[$field] = $col ? trim((string) $sheet->getCell($col.$r)->getFormattedValue()) : '';
            }
            if (implode('', $values) !== '') {
                $rows[$r] = $values;
            }
        }

        return $rows;
    }

    /** Нормализованный вид значения для сравнения; null — не удалось разобрать. */
    private function normalize(string $field, string $value): ?string
    {
        $value = trim($value);
        try {
            return match ($field) {
                'working_days', 'allowed_days' => $this->formatDays($this->parseDays($value, true)),
                'free_day' => $value === '' ? '' : (self::DAYS[$this->parseDays($value, true)[0] ?? 0] ?? throw new \InvalidArgumentException),
                'working_lesson_numbers', 'lesson_numbers', 'avoid' => $this->formatPairsMap($this->parsePairsMap($value, true)),
                'allowed_pairs' => implode(', ', $this->parseList($value, true)),
                'max_lessons_per_day', 'max_hours_per_week', 'students_count', 'capacity', 'max_per_day', 'weight', 'shift' => $value === '' ? '' : (is_numeric($value) ? (string) (int) $value : throw new \InvalidArgumentException),
                'is_active', 'only_double' => $value === '' ? 'нет' : ($this->parseBool($value, true) ? 'да' : 'нет'),
                'buildings' => implode(', ', array_map(fn ($id, $p) => $this->buildingName($id).($p ? '*' : ''), array_keys($b = $this->parseBuildings($value, true)), $b)),
                'pref_rooms', 'can_rooms' => collect($this->parseRooms($value, true))->map(fn ($id) => $this->roomLabel(Room::with('building')->find($id)))->sort()->implode(', '),
                'type', 'room_type' => $value === '' || RoomType::where('name', $value)->exists() ? $value : throw new \InvalidArgumentException,
                default => $value,
            };
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** @return array<int, int> */
    private function parseDays(string $value, bool $strict = false): array
    {
        $days = [];
        foreach (preg_split('/[\s,;]+/u', mb_strtolower(trim($value)), -1, PREG_SPLIT_NO_EMPTY) as $part) {
            $num = is_numeric($part) ? (int) $part : (array_search(mb_convert_case($part, MB_CASE_TITLE), self::DAYS, true) ?: 0);
            if ($num < 1 || $num > 7) {
                if ($strict) {
                    throw new \InvalidArgumentException;
                }

                continue;
            }
            $days[] = $num;
        }
        $days = array_values(array_unique($days));
        sort($days);

        return $days;
    }

    /** «1-4, 6» → [1,2,3,4,6]. @return array<int, int> */
    private function parseList(string $value, bool $strict = false): array
    {
        $list = [];
        foreach (preg_split('/[\s,]+/u', trim($value), -1, PREG_SPLIT_NO_EMPTY) as $part) {
            if (preg_match('/^(\d+)\s*[-–]\s*(\d+)$/u', $part, $m)) {
                $list = array_merge($list, range((int) $m[1], (int) $m[2]));
            } elseif (ctype_digit($part)) {
                $list[] = (int) $part;
            } elseif ($strict) {
                throw new \InvalidArgumentException;
            }
        }
        $list = array_values(array_unique(array_filter($list, fn ($n) => $n >= 1 && $n <= 8)));
        sort($list);

        return $list;
    }

    /** «Пн:1-4; Вт:2,3» → [1 => [1,2,3,4], 2 => [2,3]]. @return array<int, array<int, int>> */
    private function parsePairsMap(string $value, bool $strict = false): array
    {
        $map = [];
        foreach (preg_split('/[;\n]+/u', trim($value), -1, PREG_SPLIT_NO_EMPTY) as $chunk) {
            if (! str_contains($chunk, ':')) {
                if ($strict) {
                    throw new \InvalidArgumentException;
                }

                continue;
            }
            [$dayPart, $pairs] = explode(':', $chunk, 2);
            $days = $this->parseDays(str_replace(['-', '–'], ' ', $dayPart), $strict);
            foreach ($days as $day) {
                $map[$day] = $this->parseList($pairs, $strict);
            }
        }
        ksort($map);

        return array_filter($map);
    }

    /** @return array<int, bool> корпус → основной */
    private function parseBuildings(string $value, bool $strict = false): array
    {
        $result = [];
        foreach (preg_split('/[,;]+/u', trim($value), -1, PREG_SPLIT_NO_EMPTY) as $part) {
            $primary = str_contains($part, '*');
            $name = trim(str_replace('*', '', $part));
            $id = Building::where('short_name', $name)->orWhere('name', $name)->value('id');
            if (! $id) {
                if ($strict) {
                    throw new \InvalidArgumentException;
                }

                continue;
            }
            $result[(int) $id] = $primary;
        }

        return $result;
    }

    /** «Титова: 101, Титова: 102» → id аудиторий. @return array<int, int> */
    private function parseRooms(string $value, bool $strict = false): array
    {
        $ids = [];
        $building = null;
        foreach (preg_split('/[,;]+/u', trim($value), -1, PREG_SPLIT_NO_EMPTY) as $part) {
            $part = trim($part);
            if (str_contains($part, ':')) {
                [$b, $number] = array_map('trim', explode(':', $part, 2));
                $building = Building::where('short_name', $b)->orWhere('name', $b)->value('id');
            } else {
                $number = $part;
            }
            $id = Room::where('number', $number)->when($building, fn ($q) => $q->where('building_id', $building))->value('id');
            if (! $id) {
                if ($strict) {
                    throw new \InvalidArgumentException;
                }

                continue;
            }
            $ids[] = (int) $id;
        }

        return array_values(array_unique($ids));
    }

    private function parseBool(string $value, bool $strict = false): bool
    {
        $v = mb_strtolower(trim($value));
        if (in_array($v, ['да', 'yes', '1', 'true', '+', 'д'], true)) {
            return true;
        }
        if ($strict && ! in_array($v, ['нет', 'no', '0', 'false', '-', 'н', ''], true)) {
            throw new \InvalidArgumentException;
        }

        return false;
    }

    /** @param array<int, int|string> $days */
    private function formatDays(array $days): string
    {
        $days = array_map('intval', $days);
        sort($days);

        return implode(', ', array_map(fn ($d) => self::DAYS[$d] ?? (string) $d, $days));
    }

    /** @param array<int|string, mixed> $map */
    private function formatPairsMap(array $map): string
    {
        ksort($map);
        $parts = [];
        foreach ($map as $day => $pairs) {
            $pairs = array_map('intval', (array) $pairs);
            if (! $pairs || ! isset(self::DAYS[(int) $day])) {
                continue;
            }
            sort($pairs);
            $parts[] = self::DAYS[(int) $day].':'.$this->compactList($pairs);
        }

        return implode('; ', $parts);
    }

    /** [1,2,3,4,6] → «1-4,6». @param array<int, int> $list */
    private function compactList(array $list): string
    {
        $out = [];
        $start = $prev = null;
        foreach ($list as $n) {
            if ($start === null) {
                $start = $prev = $n;
            } elseif ($n === $prev + 1) {
                $prev = $n;
            } else {
                $out[] = $start === $prev ? (string) $start : "{$start}-{$prev}";
                $start = $prev = $n;
            }
        }
        if ($start !== null) {
            $out[] = $start === $prev ? (string) $start : "{$start}-{$prev}";
        }

        return implode(',', $out);
    }

    /** @return array<int, array<int, int>> */
    private function teacherPairsMap(Teacher $t): array
    {
        $raw = $t->working_lesson_numbers;
        if (! is_array($raw) || ! $raw) {
            return [];
        }
        if (array_keys($raw) === range(0, count($raw) - 1) && ! is_array($raw[0] ?? null)) {
            $days = $t->working_days ?: [1, 2, 3, 4, 5, 6];

            return array_fill_keys(array_map('intval', $days), array_map('intval', $raw));
        }

        return array_map(fn ($p) => array_map('intval', (array) $p), $raw);
    }

    private function roomLabel(?Room $room): string
    {
        return $room ? ($room->building?->short_name ?: $room->building?->name).': '.$room->number : '';
    }

    private function buildingName(int $id): string
    {
        $b = Building::find($id);

        return (string) ($b?->short_name ?: $b?->name);
    }
}
