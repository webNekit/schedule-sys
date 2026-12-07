<?php

declare(strict_types=1);

namespace App\Http\Livewire\Rooms;

use App\Models\Building;
use App\Models\Department;
use App\Models\Teacher;
use App\Services\Teachers\TeacherBuildingService;
use Livewire\Component;

/**
 * «Управление аудиториями» → вкладка «Преподаватели по корпусам»: корпус → его преподаватели.
 * Добавить, перевести (перетаскиванием, меню или массово), сделать корпус основным, убрать.
 */
class BuildingTeachers extends Component
{
    public ?string $notice = null;

    /** Только что изменённый корпус (0 — «Без корпуса») — подсвечивается. */
    public ?int $highlightId = null;

    /** @param array<int, int> $teacherIds */
    public function addTeachers(array $teacherIds, int $buildingId, TeacherBuildingService $service): void
    {
        $count = $service->add($teacherIds, $buildingId);
        $this->done($buildingId, $count ? "Добавлено в «{$this->name($buildingId)}»: {$count}" : 'Эти преподаватели уже работают в корпусе');
    }

    /** @param array<int, int> $teacherIds */
    public function moveTeachers(array $teacherIds, ?int $fromId, int $toId, TeacherBuildingService $service): void
    {
        $count = $service->move($teacherIds, $fromId ?: null, $toId);
        $this->done($toId, $count === 1
            ? 'Преподаватель '.$this->teacher($teacherIds[0]).' переведён в «'.$this->name($toId).'»'
            : 'Переведено в «'.$this->name($toId)."»: {$count}");
    }

    /** @param array<int, int> $teacherIds */
    public function removeTeachers(array $teacherIds, int $buildingId, TeacherBuildingService $service): void
    {
        $count = $service->remove($teacherIds, $buildingId);
        $this->done($buildingId, "Убрано из «{$this->name($buildingId)}»: {$count} (их кабинеты в этом корпусе тоже сняты)");
    }

    /**
     * @param  array<int, int>  $preferred
     * @param  array<int, int>  $possible
     */
    public function saveRooms(int $teacherId, int $buildingId, array $preferred, array $possible, TeacherBuildingService $service): void
    {
        $result = $service->setRooms($teacherId, $buildingId, $preferred, $possible);
        $this->done($buildingId, $this->teacher($teacherId).", «{$this->name($buildingId)}»: предпочитаемых аудиторий — {$result['preferred']}, возможных — {$result['possible']}");
    }

    public function makePrimary(int $teacherId, int $buildingId, TeacherBuildingService $service): void
    {
        $service->makePrimary($teacherId, $buildingId);
        $this->done($buildingId, $this->teacher($teacherId).": основной корпус — «{$this->name($buildingId)}»");
    }

    private function done(int $buildingId, string $notice): void
    {
        $this->notice = $notice;
        $this->highlightId = $buildingId;
    }

    private function name(int $buildingId): string
    {
        return $buildingId ? (string) Building::whereKey($buildingId)->value('name') : 'Без корпуса';
    }

    private function teacher(int $teacherId): string
    {
        $t = Teacher::find($teacherId);

        return (string) ($t?->short_name ?: $t?->last_name);
    }

    public function render(TeacherBuildingService $service)
    {
        $overview = $service->overview();

        return view('livewire.rooms.building-teachers', [
            'buildings' => $overview['buildings'],
            'free' => $overview['free'],
            'departments' => Department::orderBy('name')->get(['id', 'name', 'short_name']),
        ]);
    }
}
