<?php

namespace Tests;

use App\Models\BellProfile;
use App\Services\Schedule\DisciplineRuleBook;
use App\Services\Schedule\SchedulingRuleResolver;
use App\Support\SchoolCalendar;
use App\Support\TeacherDayRules;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Кэши на процесс (в вебе живут один запрос) — между тестами база откатывается.
        DisciplineRuleBook::flush();
        TeacherDayRules::flush();
        SchoolCalendar::flush();
        BellProfile::flushCache();
        SchedulingRuleResolver::useProfile(null);
    }
}
