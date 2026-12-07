<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Models\Notification;
use App\Models\ScheduleVersion;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Сервис уведомлений об изменениях расписания.
 */
class ScheduleNotificationService
{
    public function __construct(
        private readonly NotificationChannelService $channels,
    ) {}

    /**
     * Создаёт уведомление для пользователя и дублирует его во внешние каналы
     * (Email/Telegram) согласно персональным настройкам получателя.
     */
    public function notify(
        User $user,
        string $type,
        string $title,
        string $message,
        ?int $relatedId = null,
        ?string $relatedType = null,
    ): Notification {
        $notification = Notification::create([
            'user_id' => $user->id,
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'data' => $relatedId || $relatedType ? [
                'related_id' => $relatedId,
                'related_type' => $relatedType,
            ] : null,
            'is_read' => false,
        ]);

        $this->channels->dispatch($user, $title, $message);

        return $notification;
    }

    /**
     * Уведомляет о создании новой версии расписания.
     */
    public function notifyVersionCreated(
        User $user,
        ScheduleVersion $version,
        int $totalLessons,
        int $conflicts,
        int $qualityScore,
    ): void {
        $this->notify(
            $user,
            'schedule_generated',
            'Расписание сгенерировано',
            "Версия «{$version->name}»: {$totalLessons} занятий, {$conflicts} конфликтов, качество {$qualityScore}%",
            $version->id,
            ScheduleVersion::class,
        );
    }

    /**
     * Уведомляет о публикации расписания.
     */
    public function notifyVersionPublished(
        User $user,
        ScheduleVersion $version,
    ): void {
        $this->notify(
            $user,
            'schedule_published',
            'Расписание опубликовано',
            "Версия «{$version->name}» переведена в статус опубликованного.",
            $version->id,
            ScheduleVersion::class,
        );
    }

    /**
     * Уведомляет о конфликтах, превышающих порог.
     */
    public function notifyHighConflictCount(
        User $user,
        ScheduleVersion $version,
        int $conflictCount,
        int $errorCount,
    ): void {
        $this->notify(
            $user,
            'high_conflicts',
            'Много конфликтов в расписании',
            "Версия «{$version->name}»: {$conflictCount} конфликтов ({$errorCount} ошибок). Требуется проверка.",
            $version->id,
            ScheduleVersion::class,
        );
    }

    /**
     * Уведомляет о низком качестве генерации.
     */
    public function notifyLowQualityScore(
        User $user,
        ScheduleVersion $version,
        int $qualityScore,
    ): void {
        $this->notify(
            $user,
            'low_quality',
            'Низкое качество расписания',
            "Версия «{$version->name}»: оценка качества {$qualityScore}% (рекомендуется > 70%).",
            $version->id,
            ScheduleVersion::class,
        );
    }

    /**
     * Уведомляет об изменениях в опубликованном расписании.
     */
    public function notifyScheduleChanged(
        User $user,
        ScheduleVersion $version,
        string $changeType,
        string $description,
    ): void {
        $this->notify(
            $user,
            'schedule_changed',
            'Изменения в расписании',
            "Версия «{$version->name}»: {$changeType}. {$description}",
            $version->id,
            ScheduleVersion::class,
        );
    }

    /**
     * Уведомляет всех пользователей департамента об изменениях.
     */
    public function notifyDepartmentUsers(
        int $departmentId,
        string $type,
        string $title,
        string $message,
        ?int $relatedId = null,
        ?string $relatedType = null,
    ): void {
        $users = User::where('department_id', $departmentId)->get();

        foreach ($users as $user) {
            $this->notify($user, $type, $title, $message, $relatedId, $relatedType);
        }
    }

    /**
     * Отправляет массовые уведомления о дефиците часов.
     *
     * @param  array<int, array<string, mixed>>  $deficitReport
     */
    public function notifyHoursDeficit(
        array $deficitReport,
        int $departmentId,
    ): void {
        if (empty($deficitReport)) {
            return;
        }

        $grouped = collect($deficitReport)->groupBy('group_name');

        foreach ($grouped as $groupName => $groupDeficits) {
            $disciplines = $groupDeficits->pluck('discipline_name')->implode(', ');
            $hours = $groupDeficits->sum('remaining_hours');

            $this->notifyDepartmentUsers(
                $departmentId,
                'hours_deficit',
                "Дефицит часов — {$groupName}",
                "Нехватка {$hours} часов по дисциплинам: {$disciplines}",
            );
        }
    }

    /**
     * Получает непрочитанные уведомления пользователя.
     */
    public function getUnreadNotifications(User $user, int $limit = 50): Collection
    {
        return Notification::where('user_id', $user->id)
            ->where('is_read', false)
            ->orderBy('created_at', 'desc')
            ->limit($limit)
            ->get();
    }

    /**
     * Помечает уведомления как прочитанные.
     */
    public function markAsRead(User $user, ?int $notificationId = null): int
    {
        $query = Notification::where('user_id', $user->id)->where('is_read', false);

        if ($notificationId) {
            $query->where('id', $notificationId);
        }

        return $query->update(['is_read' => true]);
    }

    /**
     * Помечает все уведомления департамента как прочитанные.
     */
    public function markDepartmentAsRead(int $departmentId): int
    {
        $userIds = User::where('department_id', $departmentId)->pluck('id');

        return Notification::whereIn('user_id', $userIds)
            ->where('is_read', false)
            ->update(['is_read' => true]);
    }

    /**
     * Очищает старые уведомления (старше 30 дней).
     */
    public function cleanupOldNotifications(int $days = 30): int
    {
        $cutoffDate = now()->subDays($days)->toDateString();

        return Notification::where('created_at', '<', $cutoffDate)
            ->delete();
    }
}
