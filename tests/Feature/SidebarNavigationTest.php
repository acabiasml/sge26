<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DiaryAssessment;
use App\Models\DiaryAttendanceEntry;
use App\Models\IssuedDocument;
use App\Models\Person;
use App\Models\PersonSchoolRole;
use App\Models\School;
use App\Models\StudentAcademicHistory;
use App\Models\StudentAcademicHistoryYear;
use App\Models\User;
use App\Support\SidebarNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SidebarNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_shortcuts_count_days_by_task_and_respect_user_role_school_and_period(): void
    {
        $school = School::create(['name' => 'Escola']);
        $other = School::create(['name' => 'Outra']);
        $person = Person::create(['full_name' => 'Gestora']);
        $person->schoolRoles()->create(['role' => PersonSchoolRole::ROLE_MANAGER, 'school_id' => $school->id, 'active' => true]);
        $user = User::factory()->create(['person_id' => $person->id]);
        $log = function (string $type, int $days, array $overrides = []) use ($user, $school) {
            AuditLog::insert($overrides + [
                'actor_user_id' => $user->id, 'actor_role' => PersonSchoolRole::ROLE_MANAGER,
                'school_id' => $school->id, 'action' => 'created', 'auditable_type' => $type,
                'created_at' => today()->subDays($days),
            ]);
        };
        for ($i = 0; $i < 5; $i++) {
            $log(DiaryAttendanceEntry::class, 0);
            $log(DiaryAssessment::class, 0);
            $log(Person::class, $i, ['actor_role' => PersonSchoolRole::ROLE_TEACHER]);
            $log(Person::class, $i, ['school_id' => $other->id]);
            $log(Person::class, $i, ['actor_user_id' => null]);
            $log(Person::class, $i + 30);
        }
        $log(StudentAcademicHistory::class, 1);
        $log(StudentAcademicHistoryYear::class, 2);
        $log(IssuedDocument::class, 4);
        $log(IssuedDocument::class, 5);
        $log(IssuedDocument::class, 6);

        $menu = app(SidebarNavigation::class)->forUser($user);
        $this->assertSame(['document-issuance.index', 'student-histories.index', 'teacher-diaries.index'],
            $menu['shortcuts']->pluck('key')->all());
    }

    public function test_changing_view_rebuilds_all_links_and_shortcuts_with_permitted_destinations(): void
    {
        $person = Person::create(['full_name' => 'Pessoa com três vínculos']);
        foreach ([PersonSchoolRole::ROLE_ADMINISTRATOR, PersonSchoolRole::ROLE_TEACHER, PersonSchoolRole::ROLE_STUDENT] as $role) {
            $person->schoolRoles()->create(['role' => $role, 'active' => true]);
        }
        $user = User::factory()->create(['person_id' => $person->id]);
        foreach ([
            PersonSchoolRole::ROLE_ADMINISTRATOR => ['people.index', 'enrollments.index', 'document-issuance.index'],
            PersonSchoolRole::ROLE_TEACHER => ['teacher-diaries.index', 'teacher-schedules.index', 'dashboard.calendar'],
            PersonSchoolRole::ROLE_STUDENT => ['student-diaries.index', 'people.student-map.show', 'dashboard.calendar'],
        ] as $role => $expected) {
            $user->preferred_role_view = $role;
            $menu = app(SidebarNavigation::class)->forUser($user);
            $keys = collect($menu['groups'])->pluck(2)->flatten(1)->pluck('key');
            $this->assertSame($expected, $menu['shortcuts']->pluck('key')->all());
            $this->assertSame($role === PersonSchoolRole::ROLE_ADMINISTRATOR, $keys->contains('audit-logs.index'));
            $this->assertSame($role === PersonSchoolRole::ROLE_STUDENT, $keys->contains('people.student-map.show#section-documentos'));
            $this->assertSame($role !== PersonSchoolRole::ROLE_STUDENT, $keys->contains('teacher-diaries.index'));
        }
        $this->actingAs($user)->get(route('documents.verify.form'))->assertOk()
            ->assertSee('id="sidebarSearch"', false)->assertSee('id="headingDocuments"', false)
            ->assertDontSee(route('audit-logs.index'));
    }
}
