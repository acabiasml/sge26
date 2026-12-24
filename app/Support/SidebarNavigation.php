<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\Person;
use App\Models\PersonSchoolRole;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class SidebarNavigation
{
    public function __construct(private readonly Request $request) {}

    public function forUser(User $user): array
    {
        $manage = $user->canManagePeople();
        $teacher = $user->hasActiveRole(PersonSchoolRole::ROLE_TEACHER) || $user->hasTeachingDiaries();
        $student = $user->hasStudentMap();
        $person = $this->request->route('person');
        $personId = $person instanceof Person ? $person->id : (is_numeric($person) ? (int) $person : null);
        $life = $this->request->routeIs('people.student-map.show', 'people.histories.*');
        $own = $life && $personId === $user->person_id;

        $routine = $records = $archive = $admin = [];
        if ($manage) {
            $routine[] = $this->link('enrollments.index', 'navigation.enrollments', 'user-graduate', ['enrollments.*', 'classes.enrollments.*'], 'students');
            if ($life && ! $own && $person) {
                $routine[] = $this->link('people.student-map.show', 'navigation.school_life', 'graduation-cap', true, parameters: [$person]);
            }
            $routine[] = $this->link('teacher-diaries.index', 'navigation.diary_management', 'book-open', keywords: 'grades');
            $routine[] = $this->link('attendance-justifications.index', 'navigation.absence_justifications', 'notes-medical', keywords: 'absence');
            $routine[] = $this->link('student-histories.index', 'navigation.school_histories', 'file-alt', keywords: 'transfers');
            $records[] = $this->link('people.index', 'navigation.people', 'users', ! $life && $this->request->routeIs('people.*'), 'people');
        } elseif ($teacher) {
            $routine[] = $this->link('teacher-diaries.index', 'navigation.diaries', 'book-open', keywords: 'grades');
        }
        if ($manage || $user->canManageSchools()) {
            $records[] = $this->link('schools.index', 'navigation.schools_years', 'school', ['schools.*', 'academic-years.*'], 'classes');
        }
        if ($manage) {
            $records[] = $this->link('courses.index', 'navigation.courses', 'graduation-cap', ['courses.*', 'technical-programs.*', 'free-courses.*', 'free-course-certificates.*', 'credential-archive.*'], 'courses');
            $archive[] = $this->link('school-archive.schools', 'Painel e arquivo', 'folder-open', $this->request->routeIs('school-archive.*') && ! $this->request->routeIs('school-archive.community'));
            $archive[] = $this->link('credential-registry.index', 'Livros de escrituração', 'book', ['credential-registry.*', 'institutional-records.*'], 'registry');
            $archive[] = $this->link('data-quality.index', 'navigation.compliance', 'clipboard-check', keywords: 'quality');
            $archive[] = $this->link('management-substitutions.index', 'Substituições na gestão', 'user-clock');
        }
        if ($manage || $user->visibleSchoolIds() !== []) {
            $archive[] = $this->link('school-archive.community', 'Consulta institucional', 'building', ['school-archive.community']);
        }

        $personal = [$this->link('dashboard.calendar', 'navigation.school_calendar', 'calendar-alt', ['dashboard.calendar'])];
        if ($teacher) {
            $personal[] = $this->link('teacher-schedules.index', 'navigation.my_schedules', 'clock');
        }
        $documents = [
            $this->link('document-issuance.index', 'navigation.issuance_center', 'print', keywords: 'issue'),
            $this->link('document-signatures.index', 'Assinaturas digitais', 'signature', keywords: 'sign'),
        ];
        if ($student) {
            $personal[] = $this->link('student-diaries.index', 'navigation.my_diary', 'book-reader', keywords: 'grades');
            $personal[] = $this->link('people.student-map.show', 'navigation.my_school_life', 'graduation-cap', $own, parameters: [$user->person_id]);
            $documents[] = $this->link('people.student-map.show', 'dashboard.personal_documents', 'folder-open', false, parameters: [$user->person_id], fragment: '#section-documentos');
        }
        $personal[] = $this->link('profile.edit', 'navigation.my_profile', 'user-circle', keywords: 'profile');
        $documents[] = $this->link('official-documents.create', 'Documentos oficiais', 'file-signature', keywords: 'editor');
        $documents[] = $this->link('documents.verify.form', 'navigation.verify_authenticity', 'certificate', ['documents.verify', 'documents.verify.*']);
        $messages = [
            $this->link('support.user.index', 'support.messages', 'comments', ['support.user.*'], 'support'),
            $this->link('announcements.received', $manage ? 'dashboard.received_announcements' : 'navigation.announcements', 'bullhorn', ['announcements.received']),
        ];
        if ($manage) {
            $messages[] = $this->link('announcements.index', 'dashboard.manage_announcements', 'edit', $this->request->routeIs('announcements.*') && ! $this->request->routeIs('announcements.received'));
        }
        if ($user->isAdministrator()) {
            $admin[] = $this->link('support.admin.index', 'support.center', 'headset', ['support.admin.*'], 'support');
            $admin[] = $this->link('history-curriculum.index', 'navigation.areas_components', 'layer-group', ['history-curriculum.*', 'knowledge-areas.*']);
            $admin[] = $this->link('audit-logs.index', 'navigation.audit', 'history', ['audit-logs.*', 'operation-failures.index'], 'audit');
        }

        $groups = [
            'AcademicRoutine' => ['navigation.academic_routine', 'book', $routine],
            'SchoolManagement' => ['navigation.records', 'address-book', $records],
            'Documents' => ['navigation.documents', 'file-alt', $documents],
            'SchoolArchive' => ['Secretaria Escolar', 'archive', $archive],
            'Communication' => ['navigation.communication', 'comments', $messages],
            'Personal' => ['navigation.my_area', 'user-circle', $personal],
            'Administration' => ['navigation.administration', 'cog', $admin],
        ];

        $defaults = match (true) {
            $manage => ['people.index', 'enrollments.index', 'document-issuance.index'],
            $teacher => ['teacher-diaries.index', 'teacher-schedules.index', 'dashboard.calendar'],
            $student => ['student-diaries.index', 'people.student-map.show', 'dashboard.calendar'],
            default => ['dashboard.calendar', 'announcements.received'],
        };
        $links = collect($groups)->pluck(2)->flatten(1)->keyBy('key');
        $shortcuts = collect([...$this->frequent($user), ...$defaults])
            ->unique()->map(fn ($key) => $links->get($key))->filter()->take(3);

        return compact('groups', 'shortcuts');
    }

    private function link(string $route, string $title, string $icon, array|bool|null $active = null, ?string $keywords = null, array $parameters = [], string $fragment = ''): array
    {
        return [
            'key' => $route.$fragment,
            'url' => route($route, $parameters).$fragment,
            'title' => __($title),
            'icon' => $icon,
            'active' => is_bool($active) ? $active : $this->request->routeIs(...($active ?? [explode('.', $route)[0].'.*'])),
            'keywords' => $keywords ? __('navigation.search_terms.'.$keywords) : '',
        ];
    }

    /** Conta dias distintos por tarefa para que um lançamento coletivo não domine os atalhos. */
    private function frequent(User $user): array
    {
        $role = $user->currentView();
        if (! in_array($role, [PersonSchoolRole::ROLE_ADMINISTRATOR, PersonSchoolRole::ROLE_MANAGER, PersonSchoolRole::ROLE_TEACHER], true)) {
            return [];
        }

        $schools = $user->visibleSchoolIds();
        sort($schools);

        return Cache::remember('sidebar:'.$user->id.':'.$role.':'.md5(implode(',', $schools)), now()->addHours(6), function () use ($user, $role, $schools) {
            $tasks = [
                'people.index' => ['Person', 'PersonContact', 'PersonSchoolRole', 'PersonRelationship'],
                'enrollments.index' => ['StudentEnrollment', 'StudentPeriodConvalidation'],
                'teacher-diaries.index' => ['DiaryContent', 'DiaryAttendanceRecord', 'DiaryAttendanceEntry', 'DiaryAssessment', 'DiaryAssessmentResult', 'DiaryPeriodConfirmation'],
                'attendance-justifications.index' => ['DiaryAttendanceJustification'],
                'student-histories.index' => ['StudentAcademicHistory', 'StudentAcademicHistoryYear'],
                'schools.index' => ['School', 'AcademicYear', 'AcademicPeriod', 'SchoolClass'],
                'courses.index' => ['AcademicCourse', 'TechnicalProgram', 'FreeCourse', 'FreeCourseOffering'],
                'document-issuance.index' => ['IssuedDocument'],
                'document-signatures.index' => ['DocumentSignatureVersion'],
                'official-documents.create' => ['OfficialDocument'],
                'credential-registry.index' => ['CredentialBook'],
                'announcements.index' => ['Announcement'],
                'management-substitutions.index' => ['ManagementSubstitution'],
                'history-curriculum.index' => ['HistoryCurriculumComponent', 'KnowledgeArea'],
            ];
            $routes = [];
            foreach ($tasks as $route => $models) {
                foreach ($models as $model) {
                    $routes['App\\Models\\'.$model] = $route;
                }
            }

            $activity = AuditLog::query()
                ->where('actor_user_id', $user->id)->where('actor_role', $role)
                ->when($role !== PersonSchoolRole::ROLE_ADMINISTRATOR, fn ($query) => $query->whereIn('school_id', $schools))
                ->where('created_at', '>=', today()->subDays(29))
                ->whereIn('auditable_type', array_keys($routes))
                ->selectRaw('auditable_type, DATE(created_at) as activity_day')
                ->distinct()->orderByDesc('activity_day')->orderBy('auditable_type')->toBase()->get();

            return $activity->groupBy(fn ($row) => $routes[$row->auditable_type])
                ->map(fn ($rows) => $rows->pluck('activity_day')->unique()->count())
                ->sortDesc()->keys()->all();
        });
    }
}
