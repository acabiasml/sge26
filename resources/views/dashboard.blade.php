@extends('layouts.app')

@section('title', __('navigation.home'))
@section('page-title', __('navigation.home'))

@push('styles')
    <link href="{{ asset('template/css/sge-dashboard-access.css') }}?v={{ filemtime(public_path('template/css/sge-dashboard-access.css')) }}" rel="stylesheet">
@endpush

@push('scripts')
    <script src="{{ asset('template/js/sge-dashboard-calendar.js') }}?v={{ filemtime(public_path('template/js/sge-dashboard-calendar.js')) }}" defer></script>
@endpush

@section('content')
    @php
        $user = auth()->user();
        $name = \Illuminate\Support\Str::before(trim($user->name), ' ');
        $school = $enrollment?->schoolClass?->academicYear?->school ?? ($contextSchools->count() === 1 ? $contextSchools->first() : null);
        $showSchoolName = $school !== null;
        $dateLocale = app()->getLocale() === 'it' ? 'j F' : 'j \d\e F';
        $manage = $user->canManagePeople();
        $admin = $user->isAdministrator();
    @endphp

    <div class="sge-home">
        <header class="sge-home-context">
            <div>
                <h2>{{ __('dashboard.hello', ['name' => $name]) }}</h2>
                <p>{{ $role ? __('roles.roles.'.$role) : __('roles.no_active_role') }}
                    @if ($showSchoolName)<span>· {{ $school->name }}</span>
                    @elseif ($admin || $contextSchools->count() > 1)<span>· {{ $admin ? __('roles.global') : __('dashboard.multiple_schools') }}</span>@endif
                    @if ($enrollment?->schoolClass)<span>· {{ $enrollment->schoolClass->name }}</span>@endif
                    @if ($currentPeriod)<span>· {{ $currentPeriod->name }}</span>@endif
                </p>
            </div>
            <time class="sge-home-date" datetime="{{ $today->toDateString() }}">
                <i class="fas fa-calendar-day" aria-hidden="true"></i>
                <span>{{ ucfirst($today->translatedFormat('l')) }}<strong>{{ $today->translatedFormat($dateLocale) }}</strong></span>
            </time>
        </header>

        @if ($teacherOverview === null)
            @include('dashboard._shortcuts')
        @endif

        <div class="sge-home-content">
            <div class="sge-home-agenda">
                @include('dashboard._calendar-panel', [
                    'calendarRoute' => 'dashboard',
                    'calendarQuery' => $manage ? request()->only(['docente', 'unidade', 'acesso', 'teacher_access_page']) : [],
                ])
            </div>
            <div class="sge-home-work">
                @if ($admin)
                    <section class="sge-home-panel sge-home-support" aria-labelledby="home-support-title">
                        <div class="sge-home-card-heading">
                            <span class="sge-home-icon" aria-hidden="true"><i class="fas fa-headset"></i></span>
                            <div>
                                <h2 id="home-support-title">{{ __('support.center') }}</h2>
                                <p>{{ trans_choice('dashboard.waiting_support', $waitingSupport) }}</p>
                            </div>
                        </div>
                        <a class="btn btn-primary" href="{{ route('support.admin.index', ['situacao' => 'waiting']) }}">{{ __('dashboard.open_support_queue') }}</a>
                    </section>

                    @if ($complianceSchools->isNotEmpty())
                        <section class="sge-home-panel sge-home-stacked" aria-labelledby="home-compliance-title">
                            <h2 id="home-compliance-title">{{ __('dashboard.school_pending_registrations') }}</h2>
                            <ul class="sge-home-rows">
                                @foreach ($complianceSchools as $unit)
                                    <li><a href="{{ route('data-quality.index', ['school_id' => $unit->school_id]) }}">{{ $unit->school->name }}</a>
                                        <span>{{ trans_choice('dashboard.pending_registrations', $unit->pending_count) }}</span></li>
                                @endforeach
                            </ul>
                        </section>
                    @endif
                @endif

                @if ($manage && $teacherLastAccess !== null)
                    <livewire:screen-listing screen="teacher-access" />
                @endif

                @if ($manage)
                    <section class="sge-home-panel sge-home-stacked" aria-labelledby="home-closing-title">
                        <div class="sge-home-section-heading">
                            <h2 id="home-closing-title">{{ __('dashboard.closing_periods') }}</h2>
                            <a href="{{ route('teacher-diaries.index') }}">{{ __('dashboard.review_diaries') }}</a>
                        </div>
                        @if ($pendingPeriods->isNotEmpty())
                            <ul class="sge-home-rows">
                                @foreach ($pendingPeriods as $period)
                                    <li>
                                        <div><a href="{{ route('academic-years.periods.index', $period->academicYear) }}">{{ $period->name }} · {{ $period->academicYear->name }}</a>
                                            <small>{{ $period->academicYear->school->name }}</small></div>
                                        <span>{{ __($period->ends_at->lt($today) ? 'dashboard.period_ended_on' : 'dashboard.period_ends_on', ['date' => $period->ends_at->format('d/m')]) }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <p>{{ __('dashboard.no_pending_closings') }}</p>
                        @endif
                    </section>
                @endif

                @if ($teacherOverview !== null)
                    <section class="sge-home-panel sge-home-stacked" aria-labelledby="home-today-classes-title">
                        <div class="sge-home-section-heading">
                            <div class="sge-home-card-heading">
                                <span class="sge-home-icon" aria-hidden="true"><i class="fas fa-chalkboard-teacher"></i></span>
                                <h2 id="home-today-classes-title">{{ __('dashboard.classes_today') }}</h2>
                            </div>
                            <a href="{{ route('teacher-schedules.index') }}">{{ __('dashboard.my_schedules') }}</a>
                        </div>
                        @if ($teacherOverview['classesToday']->isNotEmpty())
                            <ul class="sge-home-rows">
                                @foreach ($teacherOverview['classesToday'] as $slot)
                                    @php
                                        $assignment = $slot->componentAssignment;
                                        $class = $slot->schedule->schoolClass;
                                        $diary = [$class, $assignment->component, 'focus_date' => $today->toDateString()];
                                    @endphp
                                    <li>
                                        <div><strong>{{ $assignment->component->name }} · {{ $class->name }}</strong>
                                            <small>{{ substr($slot->starts_at, 0, 5) }}–{{ substr($slot->ends_at, 0, 5) }} · {{ $class->academicYear->school->name }}</small></div>
                                        <div class="sge-home-actions">
                                            <a class="btn btn-primary btn-sm" href="{{ route('teacher-diaries.attendance', $diary + ['starts_at' => $today->toDateString(), 'ends_at' => $today->toDateString()]) }}">{{ __('dashboard.attendance') }}</a>
                                            <a class="btn btn-outline-primary btn-sm" href="{{ route('teacher-diaries.contents', $diary + ['dates' => $today->toDateString()]) }}">{{ __('dashboard.contents') }}</a>
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <p>{{ __('dashboard.no_classes_today') }}</p>
                        @endif
                    </section>

                    <section class="sge-home-panel sge-home-stacked" aria-labelledby="teacher-diaries-heading">
                        <div class="sge-home-section-heading">
                            <h2 id="teacher-diaries-heading">{{ __('dashboard.diaries_to_review') }}</h2>
                            <a href="{{ route('teacher-diaries.index') }}">{{ __('dashboard.my_diaries') }}</a>
                        </div>
                        @if ($teacherOverview['pending']->isNotEmpty())
                            <ul class="sge-home-rows">
                                @foreach ($teacherOverview['pending'] as $diary)
                                    <li>
                                        <div><a href="{{ route('teacher-diaries.show', [$diary['assignment']->schoolClass, $diary['assignment']->component, 'period' => $diary['period']->id]) }}#section-situacao">{{ $diary['assignment']->component->name }} · {{ $diary['assignment']->schoolClass->name }}</a>
                                            <small>{{ $diary['assignment']->schoolClass->academicYear->school->name }} · {{ $diary['period']->name }}</small></div>
                                        <span>{{ collect([
                                            $diary['state']['content_without_attendance'] !== [] ? __('dashboard.attendance') : null,
                                            $diary['state']['attendance_without_content'] !== [] ? __('dashboard.contents') : null,
                                            $diary['state']['missing_grades'] > 0 ? __('dashboard.grades') : null,
                                        ])->filter()->join(' · ') }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <p>{{ __('dashboard.no_diaries_to_review') }}</p>
                        @endif
                    </section>
                @endif

                <section class="sge-home-panel sge-home-stacked" aria-labelledby="announcements-heading">
                    <div class="sge-home-section-heading">
                        <div class="sge-home-card-heading">
                            <span class="sge-home-icon" aria-hidden="true"><i class="fas fa-bell"></i></span>
                            <h2 id="announcements-heading">{{ __('dashboard.unread_announcements') }}</h2>
                        </div>
                        <a href="{{ route('announcements.received') }}">{{ __('dashboard.view_announcements') }}</a>
                    </div>
                    @foreach ($announcements as $announcement)
                        <details class="sge-home-notice" data-home-announcement="{{ $announcement->id }}">
                            <summary>{{ $announcement->title }}<small>{{ $announcement->school?->name ?? __('dashboard.global') }}</small></summary>
                            <p class="sge-home-notice-body">{{ $announcement->body }}</p>
                            <form method="POST" action="{{ route('announcements.seen', $announcement) }}">
                                @csrf
                                <input type="hidden" name="voltar" value="1">
                                <button type="submit" class="btn btn-sm btn-outline-primary">{{ __('dashboard.mark_announcement_read') }}</button>
                            </form>
                        </details>
                    @endforeach
                    <p data-home-announcements-empty @if ($announcements->isNotEmpty()) hidden @endif>{{ __('dashboard.no_unread_announcements') }}</p>
                </section>

                <section class="sge-home-panel sge-home-stacked" aria-labelledby="home-events-title">
                    <div class="sge-home-card-heading">
                        <span class="sge-home-icon" aria-hidden="true"><i class="fas fa-clock"></i></span>
                        <h2 id="home-events-title">{{ __('dashboard.upcoming_events') }}</h2>
                    </div>
                    @if ($upcomingEvents->isNotEmpty())
                        <ul class="sge-home-rows">
                            @foreach ($upcomingEvents as $event)
                                <li><div><strong>{{ $event->title ?: __($event->label()) }}</strong><small>{{ $event->academicYear->school->name }}</small></div>
                                    <time datetime="{{ $event->date->toDateString() }}">{{ $event->date->format('d/m') }}</time></li>
                            @endforeach
                        </ul>
                    @else
                        <p>{{ __('dashboard.no_upcoming_events') }}</p>
                    @endif
                </section>
            </div>
        </div>
    </div>
@endsection
