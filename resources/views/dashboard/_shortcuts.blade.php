<nav class="sge-home-panel sge-home-stacked" aria-labelledby="home-actions-title">
    <h2 id="home-actions-title">{{ __('dashboard.quick_access') }}</h2>
    <ul class="sge-home-link-list">
        @if ($manage)
            @if ($admin)
                <li><a href="{{ route('schools.index') }}">{{ __('dashboard.schools') }}</a></li>
                <li><a href="{{ route('data-quality.index') }}">{{ __('dashboard.compliance') }}</a></li>
                <li><a href="{{ route('support.admin.index') }}">{{ __('support.center') }}</a></li>
            @else
                <li><a href="{{ route('enrollments.index') }}">{{ __('dashboard.enrollments') }}</a></li>
                <li><a href="{{ route('document-issuance.index') }}">{{ __('navigation.issuance_center') }}</a></li>
                <li><a href="{{ route('data-quality.index') }}">{{ __('dashboard.compliance') }}</a></li>
            @endif
            @if ($periodYears->count() === 1)
                <li><a href="{{ route('academic-years.periods.index', $periodYears->first()) }}">{{ __('dashboard.periods') }}</a></li>
            @elseif ($periodYears->isNotEmpty())
                <li class="sge-home-periods">
                    <details>
                        <summary>{{ __('dashboard.periods') }}</summary>
                        <ul>
                            @foreach ($periodYears as $year)
                                <li><a href="{{ route('academic-years.periods.index', $year) }}">{{ $year->school->name }} · {{ $year->name }} · {{ $year->referenceYearsLabel() }}</a></li>
                            @endforeach
                        </ul>
                    </details>
                </li>
            @endif
            <li><a href="{{ route('dashboard.indicators') }}">{{ __('dashboard.indicators') }}</a></li>
        @elseif ($user->hasStudentMap())
            @php($studentLife = route('people.student-map.show', $user->person_id))
            @if ($enrollment)
                <li><a href="{{ route('student-diaries.schedule', $enrollment) }}">{{ __('dashboard.my_schedule') }}</a></li>
            @endif
            <li><a href="{{ route('student-diaries.index') }}">{{ __('dashboard.my_diary') }}</a></li>
            @if ($enrollment)
                <li><a href="{{ $studentLife }}#section-documentos">{{ __('dashboard.report_card') }}</a></li>
            @endif
            <li><a href="{{ $studentLife }}">{{ __('dashboard.my_school_life') }}</a></li>
        @else
            <li><a href="{{ route('support.user.index') }}">{{ __('support.messages') }}</a></li>
            @if ($user->person_id)
                <li><a href="{{ route('document-issuance.index', ['type' => 'person-record']) }}">{{ __('dashboard.personal_documents') }}</a></li>
            @endif
        @endif
    </ul>
</nav>
