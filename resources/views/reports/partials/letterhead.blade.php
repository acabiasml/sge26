@if($showLetterhead ?? true)
<header class="letterhead {{ ($repeatOnEveryPage ?? true) ? 'letterhead-repeat' : '' }}">
    <table class="letterhead-table">
        <tr>
            <td class="letterhead-logo">
                @if ($letterhead['maintainer_logo'] ?? null)
                    <img src="{{ $letterhead['maintainer_logo'] }}" alt="Centro Técnico Juvenil de Jarudore">
                @endif
            </td>
            <td class="letterhead-center">
                @foreach (($letterhead['lines'] ?? []) as $index => $line)
                    <div class="letterhead-line {{ $index === 0 || ($index === 2 && ($letterhead['school'] ?? null)) ? 'letterhead-line-main' : '' }}">{{ $line }}</div>
                @endforeach
                @if(filled($letterhead['authorization_line'] ?? null))
                    <div class="letterhead-line">{{ $letterhead['authorization_line'] }}</div>
                @endif

                <h1 class="document-title">{{ $title }}</h1>
            </td>
            <td class="letterhead-logo">
                @if ($letterhead['school_logo'] ?? null)
                    <img src="{{ $letterhead['school_logo'] }}" alt="Logo da escola">
                @endif
            </td>
        </tr>
    </table>
</header>
@endif
@foreach(($showRenewalNotices ?? true) ? ($issuedDocument->payload['authorization_renewal_notices'] ?? $letterhead['renewal_notices'] ?? []) : [] as $notice)
    <p style="margin: 4px 0 8px; font-size: 9pt;"><strong>{{ __('Ressalva') }}</strong> — {{ $notice }}</p>
@endforeach
@php
    $documentCourses = collect();
    if (isset($course) && $course instanceof \App\Models\AcademicCourse) $documentCourses->push($course);
    if (isset($courses) && $courses instanceof \Illuminate\Support\Collection) $documentCourses = $documentCourses->concat($courses);
    if (isset($enrollment) && $enrollment instanceof \App\Models\StudentEnrollment) $documentCourses = $documentCourses->concat($enrollment->courses);
    if (isset($schoolClass) && $schoolClass instanceof \App\Models\SchoolClass) $documentCourses = $documentCourses->concat($schoolClass->courses);
    if (isset($class) && $class instanceof \App\Models\SchoolClass) $documentCourses = $documentCourses->concat($class->courses);
    if (isset($matrixGroup['courses'])) $documentCourses = $documentCourses->concat($matrixGroup['courses']);
    $documentTechnicalCourses = $documentCourses->where('stage', \App\Models\AcademicCourse::STAGE_TECHNICAL)->unique('id');
@endphp
@if($showTechnicalRegulation ?? true)
    @include('reports.partials.technical-course-regulations', ['technicalCourses' => $documentTechnicalCourses])
@endif
