<?php

namespace App\Providers;

use App\Models\Group;
use App\Models\ScheduleLesson;
use App\Observers\GroupObserver;
use App\Observers\ScheduleLessonObserver;
use App\Services\Schedule\TeacherBuildingTransfer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Правило переезда между корпусами вызывается очень часто при генерации — один экземпляр
        // (кэш корпусов и правил на запрос).
        $this->app->singleton(TeacherBuildingTransfer::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Group::observe(GroupObserver::class);
        ScheduleLesson::observe(ScheduleLessonObserver::class);

        // Вне продакшена превращаем ленивую загрузку связей (N+1) в исключение,
        // чтобы такие проблемы всплывали в разработке и тестах, а не на бою.
        Model::preventLazyLoading(! $this->app->isProduction());
    }
}
