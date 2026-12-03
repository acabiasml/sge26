<nav class="sge-home-shortcuts" aria-labelledby="home-actions-title">
    <h2 id="home-actions-title">{{ __('dashboard.quick_access') }}</h2>
    <ul class="sge-home-link-list">
        @if ($manage)
            @if ($admin)
                <li><a href="{{ route('schools.index') }}"><i class="fas fa-school" aria-hidden="true"></i><span>{{ __('dashboard.schools') }}</span></a></li>
                <li><a href="{{ route('data-quality.index') }}"><i class="fas fa-clipboard-check" aria-hidden="true"></i><span>{{ __('dashboard.compliance') }}</span></a></li>
                <li><a href="{{ route('support.admin.index') }}"><i class="fas fa-headset" aria-hidden="true"></i><span>{{ __('support.center') }}</span></a></li>
            @else
                <li><a href="{{ route('enrollments.index') }}"><i class="fas fa-user-graduate" aria-hidden="true"></i><span>{{ __('dashboard.enrollments') }}</span></a></li>
                <li><a href="{{ route('document-issuance.index') }}"><i class="fas fa-file-alt" aria-hidden="true"></i><span>{{ __('navigation.issuance_center') }}</span></a></li>
                <li><a href="{{ route('data-quality.index') }}"><i class="fas fa-clipboard-check" aria-hidden="true"></i><span>{{ __('dashboard.compliance') }}</span></a></li>
            @endif
            @if ($periodYears->count() === 1)
                <li><a href="{{ route('academic-years.periods.index', $periodYears->first()) }}"><i class="fas fa-calendar-week" aria-hidden="true"></i><span>{{ __('dashboard.periods') }}</span></a></li>
            @elseif ($periodYears->isNotEmpty())
                <li class="sge-home-periods">
                    <details>
                        <summary><i class="fas fa-calendar-week" aria-hidden="true"></i><span>{{ __('dashboard.periods') }}</span><i class="fas fa-chevron-down sge-home-periods-chevron" aria-hidden="true"></i></summary>
                        <ul>
                            @foreach ($periodYears as $year)
                                <li><a href="{{ route('academic-years.periods.index', $year) }}">{{ $year->school->name }} · {{ $year->name }} · {{ $year->referenceYearsLabel() }}</a></li>
                            @endforeach
                        </ul>
                    </details>
                </li>
            @endif
            <li><a href="{{ route('dashboard.indicators') }}"><i class="fas fa-chart-bar" aria-hidden="true"></i><span>{{ __('dashboard.indicators') }}</span></a></li>
        @elseif ($user->hasStudentMap())
            @php($studentLife = route('people.student-map.show', $user->person_id))
            @if ($enrollment)
                <li><a href="{{ route('student-diaries.schedule', $enrollment) }}"><i class="fas fa-clock" aria-hidden="true"></i><span>{{ __('dashboard.my_schedule') }}</span></a></li>
            @endif
            <li><a href="{{ route('student-diaries.index') }}"><i class="fas fa-book-open" aria-hidden="true"></i><span>{{ __('dashboard.my_diary') }}</span></a></li>
            @if ($enrollment)
                <li><a href="{{ $studentLife }}#section-documentos"><i class="fas fa-list-alt" aria-hidden="true"></i><span>{{ __('dashboard.report_card') }}</span></a></li>
            @endif
            <li><a href="{{ $studentLife }}"><i class="fas fa-graduation-cap" aria-hidden="true"></i><span>{{ __('dashboard.my_school_life') }}</span></a></li>
        @else
            <li><a href="{{ route('support.user.index') }}"><i class="fas fa-comments" aria-hidden="true"></i><span>{{ __('support.messages') }}</span></a></li>
            @if ($user->person_id)
                <li><a href="{{ route('document-issuance.index', ['type' => 'person-record']) }}"><i class="fas fa-id-card" aria-hidden="true"></i><span>{{ __('dashboard.personal_documents') }}</span></a></li>
            @endif
        @endif
    </ul>
</nav>
