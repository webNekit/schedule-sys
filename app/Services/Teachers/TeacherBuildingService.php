<?php

declare(strict_types=1);

namespace App\Services\Teachers;

use App\Models\Building;
use App\Models\Room;
use App\Models\Teacher;
use App\Models\TeacherBuilding;
use App\Models\TeacherRoom;
use Illuminate\Support\Facades\DB;

/**
 * Корпуса преподавателей «наоборот»: корпус → его преподаватели (teacher_buildings) и их
 * аудитории в корпусе (teacher_rooms: приоритет 1 — предпочитаемая, 2 — возможная).
 * Правила — как в карточке преподавателя: первый корпус — основной; при уходе из корпуса
 * снимаются и кабинеты преподавателя в этом корпусе; если убран основной — основным
 * становится другой. Преподаватель без корпусов — «без ограничений» (генератор ставит в любой).
 */
class TeacherBuildingService
{
    /**
     * @return array{buildings: array<int, array<string, mixed>>, free: array<int, array<string, mixed>>}
     */
    public function overview(): array
    {
        $teachers = Teacher::with('department:id,name,short_name')->where('is_active', true)
            ->orderBy('last_name')->orderBy('first_name')->get()->keyBy('id');
        $links = TeacherBuilding::whereIn('teacher_id', $teachers->keys())->get()->groupBy('building_id');
        // Аудитории: приоритет 1 — предпочитаемая, 2 и больше — возможная.
        $rooms = Room::with('roomType:id,name')->orderBy('sort_order')->orderBy('number')->get();
        $roomBuilding = $rooms->pluck('building_id', 'id');
        $teacherRooms = [];
        $roomPeople = [];
        foreach (TeacherRoom::whereIn('teacher_id', $teachers->keys())->get() as $tr) {
            $buildingId = $roomBuilding[$tr->room_id] ?? null;
            if (! $buildingId) {
                continue;
            }
            $kind = (int) ($tr->priority ?: 1) <= 1 ? 'pref' : 'can';
            $teacherRooms[$tr->teacher_id.'|'.$buildingId][$kind][] = (int) $tr->room_id;
            $teacher = $teachers[$tr->teacher_id];
            $roomPeople[$tr->room_id][$kind][] = (string) ($teacher->short_name ?: $teacher->last_name);
        }
        $roomsByBuilding = $rooms->groupBy('building_id');

        $withBuilding = [];
        $buildings = Building::orderBy('sort_order')->orderBy('name')->get()->map(function (Building $b) use ($links, $teachers, $teacherRooms, $roomPeople, $roomsByBuilding, &$withBuilding) {
            $rows = [];
            foreach ($links[$b->id] ?? [] as $link) {
                $teacher = $teachers[$link->teacher_id] ?? null;
                if (! $teacher) {
                    continue;
                }
                $withBuilding[$teacher->id] = true;
                $mine = $teacherRooms[$teacher->id.'|'.$b->id] ?? [];
                $rows[] = $this->row($teacher) + ['primary' => (bool) $link->is_primary, 'pref' => $mine['pref'] ?? [], 'can' => $mine['can'] ?? []];
            }
            usort($rows, fn ($a, $b) => strcmp($a['search'], $b['search']));

            return [
                'id' => $b->id, 'name' => $b->name, 'short' => (string) ($b->short_name ?: $b->name), 'active' => (bool) $b->is_active, 'teachers' => $rows,
                'rooms' => ($roomsByBuilding[$b->id] ?? collect())->map(fn (Room $r) => [
                    'id' => $r->id, 'number' => (string) $r->number, 'name' => (string) ($r->name ?? ''), 'type' => (string) ($r->roomType?->name ?? ''),
                    'active' => (bool) $r->is_active, 'pref' => $roomPeople[$r->id]['pref'] ?? [], 'can' => $roomPeople[$r->id]['can'] ?? [],
                ])->values()->all(),
            ];
        })->all();

        $free = $teachers->reject(fn (Teacher $t) => isset($withBuilding[$t->id]))
            ->map(fn (Teacher $t) => $this->row($t) + ['primary' => false, 'pref' => [], 'can' => []])->values()->all();

        return ['buildings' => $buildings, 'free' => $free];
    }

    /**
     * Добавить корпус преподавателям (остальные корпуса остаются).
     *
     * @param  array<int, int>  $teacherIds
     */
    public function add(array $teacherIds, int $buildingId): int
    {
        Building::findOrFail($buildingId);
        $count = 0;
        DB::transaction(function () use ($teacherIds, $buildingId, &$count): void {
            foreach (array_unique(array_map('intval', $teacherIds)) as $teacherId) {
                if (TeacherBuilding::where('teacher_id', $teacherId)->where('building_id', $buildingId)->exists()) {
                    continue;
                }
                TeacherBuilding::create([
                    'teacher_id' => $teacherId, 'building_id' => $buildingId,
                    'is_primary' => ! TeacherBuilding::where('teacher_id', $teacherId)->exists(),
                ]);
                $count++;
            }
        });

        return $count;
    }

    /**
     * Перевести: из корпуса $fromId в $toId (остальные корпуса остаются). Без $fromId — у
     * преподавателя остаётся только $toId. $toId = 0 — «без корпуса» (все корпуса снимаются).
     * Основной: если уходили из основного (или корпус единственный) — новый становится основным.
     *
     * @param  array<int, int>  $teacherIds
     */
    public function move(array $teacherIds, ?int $fromId, int $toId): int
    {
        if ($toId) {
            Building::findOrFail($toId);
        }
        $count = 0;
        DB::transaction(function () use ($teacherIds, $fromId, $toId, &$count): void {
            foreach (array_unique(array_map('intval', $teacherIds)) as $teacherId) {
                $links = TeacherBuilding::where('teacher_id', $teacherId)->get();
                $leave = $toId === 0 || ! $fromId
                    ? $links->where('building_id', '!=', $toId)
                    : $links->where('building_id', $fromId);
                $wasPrimary = $leave->contains('is_primary', true) || $links->isEmpty();
                if ($leave->isEmpty() && $links->contains('building_id', $toId)) {
                    continue;
                }
                $this->detach($teacherId, $leave->pluck('building_id')->map(fn ($id) => (int) $id)->all());
                if ($toId) {
                    $existing = TeacherBuilding::where('teacher_id', $teacherId)->where('building_id', $toId)->first();
                    if (! $existing) {
                        $existing = TeacherBuilding::create(['teacher_id' => $teacherId, 'building_id' => $toId, 'is_primary' => false]);
                    }
                    if ($wasPrimary || ! TeacherBuilding::where('teacher_id', $teacherId)->where('is_primary', true)->exists()) {
                        $this->setPrimary($teacherId, $toId);
                    }
                }
                $count++;
            }
        });

        return $count;
    }

    /**
     * Убрать корпус у преподавателей.
     *
     * @param  array<int, int>  $teacherIds
     */
    public function remove(array $teacherIds, int $buildingId): int
    {
        $count = 0;
        DB::transaction(function () use ($teacherIds, $buildingId, &$count): void {
            foreach (array_unique(array_map('intval', $teacherIds)) as $teacherId) {
                $count += $this->detach($teacherId, [$buildingId]);
            }
        });

        return $count;
    }

    /**
     * Аудитории преподавателя в корпусе: предпочитаемые (приоритет 1) и возможные (2).
     * Остальные его аудитории этого корпуса снимаются; в других корпусах — не трогаются.
     * Если корпуса у преподавателя ещё нет, он добавляется.
     *
     * @param  array<int, int>  $preferred
     * @param  array<int, int>  $possible
     * @return array{preferred: int, possible: int}
     */
    public function setRooms(int $teacherId, int $buildingId, array $preferred, array $possible): array
    {
        $roomIds = Room::where('building_id', $buildingId)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $preferred = array_values(array_intersect(array_unique(array_map('intval', $preferred)), $roomIds));
        $possible = array_values(array_diff(array_intersect(array_unique(array_map('intval', $possible)), $roomIds), $preferred));

        DB::transaction(function () use ($teacherId, $buildingId, $roomIds, $preferred, $possible): void {
            if (($preferred || $possible) && ! TeacherBuilding::where('teacher_id', $teacherId)->where('building_id', $buildingId)->exists()) {
                $this->add([$teacherId], $buildingId);
            }
            TeacherRoom::where('teacher_id', $teacherId)->whereIn('room_id', array_diff($roomIds, $preferred, $possible))->delete();
            foreach ([1 => $preferred, 2 => $possible] as $priority => $ids) {
                foreach ($ids as $roomId) {
                    TeacherRoom::updateOrCreate(['teacher_id' => $teacherId, 'room_id' => $roomId], ['priority' => $priority]);
                }
            }
        });

        return ['preferred' => count($preferred), 'possible' => count($possible)];
    }

    public function makePrimary(int $teacherId, int $buildingId): void
    {
        if (! TeacherBuilding::where('teacher_id', $teacherId)->where('building_id', $buildingId)->exists()) {
            $this->add([$teacherId], $buildingId);
        }
        $this->setPrimary($teacherId, $buildingId);
    }

    /**
     * Снять корпуса (и кабинеты в них); если снят основной — основным становится оставшийся.
     *
     * @param  array<int, int>  $buildingIds
     */
    private function detach(int $teacherId, array $buildingIds): int
    {
        if (! $buildingIds) {
            return 0;
        }
        $removed = TeacherBuilding::where('teacher_id', $teacherId)->whereIn('building_id', $buildingIds)->delete();
        TeacherRoom::where('teacher_id', $teacherId)->whereIn('room_id', Room::whereIn('building_id', $buildingIds)->select('id'))->delete();
        $left = TeacherBuilding::where('teacher_id', $teacherId)->orderBy('id')->get();
        if ($left->isNotEmpty() && ! $left->contains('is_primary', true)) {
            $left->first()->update(['is_primary' => true]);
        }

        return $removed;
    }

    private function setPrimary(int $teacherId, int $buildingId): void
    {
        TeacherBuilding::where('teacher_id', $teacherId)->update(['is_primary' => false]);
        TeacherBuilding::where('teacher_id', $teacherId)->where('building_id', $buildingId)->update(['is_primary' => true]);
    }

    /** @return array<string, mixed> */
    private function row(Teacher $t): array
    {
        return [
            'id' => $t->id,
            'name' => (string) ($t->short_name ?: $t->last_name),
            'dept' => (string) ($t->department?->short_name ?: $t->department?->name),
            'dept_id' => $t->department_id,
            'search' => mb_strtolower(trim($t->last_name.' '.$t->first_name.' '.$t->middle_name)),
        ];
    }
}
