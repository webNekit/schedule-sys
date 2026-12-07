<?php

declare(strict_types=1);

namespace App\Http\Livewire\Schedule;

use App\Models\Building;
use App\Models\Group;
use App\Models\Room;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\Teacher;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Component;

class DayInspector extends Component
{
    public string $date = '';

    public ?int $buildingId = null;

    public string $search = '';

    public function mount(): void
    {
        $this->date = Carbon::now()->toDateString();
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $date = Carbon::parse($this->date);
        $dayOfWeek = (int) $date->format('N');

        $versions = ScheduleVersion::whereIn('status', ['published', 'draft'])->pluck('id');
        $lessons = ScheduleLesson::with(['group', 'teacher', 'room.building', 'discipline', 'lessonType'])
            ->whereIn('version_id', $versions)
            ->whereDate('date', $this->date)
            ->where('status', '!=', 'cancelled')
            ->get();

        $buildings = Building::where('is_active', true)->orderBy('name')->get();
        $rooms = Room::with('building')->where('is_active', true)
            ->when($this->buildingId, fn ($q) => $q->where('building_id', $this->buildingId))
            ->orderBy('building_id')->orderBy('number')->get();

        $groups = Group::where('is_active', true)->orderBy('name')->get();
        $teachers = Teacher::where('is_active', true)->orderBy('last_name')->get();

        $lessonsByRoomSlot = $lessons->groupBy(fn ($l) => $l->room_id.'_'.$l->lesson_number);
        $lessonsByTeacherSlot = $lessons->groupBy(fn ($l) => $l->teacher_id.'_'.$l->lesson_number);
        $lessonsByGroup = $lessons->groupBy('group_id');

        $periodSlots = range(1, 7);

        $groupStats = $groups->map(function (Group $g) use ($lessonsByGroup, $date) {
            $gl = $lessonsByGroup[$g->id] ?? collect();
            $cnt = $gl->count();
            $nums = $gl->pluck('lesson_number')->sort()->values();
            $hasWindow = false;
            for ($i = 1; $i < $nums->count(); $i++) {
                if ($nums[$i] - $nums[$i - 1] > 1) {
                    $hasWindow = true;
                    break;
                }
            }
            $isLow = $cnt > 0 && $cnt < 3;
            $isPractice = $g->isOnPractice($date);

            return ['group' => $g, 'count' => $cnt, 'slots' => $nums->implode(','), 'hasWindow' => $hasWindow, 'isLow' => $isLow, 'isPractice' => $isPractice, 'lessons' => $gl];
        })->when($this->search !== '', fn (Collection $c) => $c->filter(fn ($s) => str_contains(mb_strtolower($s['group']->name), mb_strtolower($this->search)) || str_contains(mb_strtolower($s['group']->name.' '.$s['slots']), mb_strtolower($this->search))))->values();

        $teacherStats = $teachers->map(function (Teacher $t) use ($lessons) {
            $tl = $lessons->where('teacher_id', $t->id);
            $cnt = $tl->count();
            $nums = $tl->pluck('lesson_number')->sort()->values();
            $hasWindow = false;
            for ($i = 1; $i < $nums->count(); $i++) {
                if ($nums[$i] - $nums[$i - 1] > 1) {
                    $hasWindow = true;
                    break;
                }
            }

            return ['teacher' => $t, 'count' => $cnt, 'slots' => $nums->implode(','), 'hasWindow' => $hasWindow, 'lessons' => $tl];
        })->filter(fn ($s) => $s['count'] > 0)->sortByDesc('count')->values();

        $roomStats = $rooms->map(function (Room $r) use ($lessonsByRoomSlot, $periodSlots) {
            $occupied = 0;
            $bySlot = [];
            foreach ($periodSlots as $s) {
                $key = $r->id.'_'.$s;
                $ls = $lessonsByRoomSlot[$key] ?? collect();
                $bySlot[$s] = $ls->first();
                if ($ls->isNotEmpty()) {
                    $occupied++;
                }
            }
            $load = $occupied > 0 ? round($occupied / count($periodSlots) * 100) : 0;

            return ['room' => $r, 'occupied' => $occupied, 'load' => $load, 'bySlot' => $bySlot];
        });

        $buildingStats = $buildings->map(function (Building $b) use ($roomStats) {
            $br = $roomStats->filter(fn ($r) => $r['room']->building_id === $b->id);
            $avg = $br->avg('load') ?? 0;

            return ['building' => $b, 'rooms' => $br, 'avgLoad' => round($avg)];
        });

        $totalLessons = $lessons->count();
        $windowGroups = $groupStats->where('hasWindow', true)->count();
        $lowGroups = $groupStats->where('isLow', true)->count();
        $freeRooms = $roomStats->where('occupied', 0)->count();

        return view('livewire.schedule.day-inspector', [
            'buildings' => $buildings,
            'periodSlots' => $periodSlots,
            'groupStats' => $groupStats,
            'teacherStats' => $teacherStats,
            'roomStats' => $roomStats,
            'buildingStats' => $buildingStats,
            'totalLessons' => $totalLessons,
            'windowGroups' => $windowGroups,
            'lowGroups' => $lowGroups,
            'freeRooms' => $freeRooms,
            'dateCarbon' => $date,
        ]);
    }
}
