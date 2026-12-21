@extends('layouts.app')

@section('title', __('Frequência - ').$component->name)
@section('page-title', __('Frequência: ').$component->name)

@section('page-actions')
    <a data-navigation-return class="btn btn-sm btn-outline-secondary shadow-sm sge-icon-action" href="{{ route('teacher-diaries.show', [$schoolClass, $component, 'period' => $period->id]) }}" aria-label="{{ __('Voltar ao diário') }}" title="{{ __('Voltar ao diário') }}"><i class="fas fa-arrow-left" aria-hidden="true"></i></a>
@endsection

@section('content')
    @php($diaryStartsAt = $period->allow_diary_entries_outside_period ? $academicYear->starts_at : $period->starts_at)
    @php($diaryEndsAt = $period->allow_diary_entries_outside_period ? $academicYear->ends_at : $period->ends_at)
    <section class="card shadow mb-4" aria-labelledby="attendance-range-title">
        <div class="card-header py-3 d-flex justify-content-between align-items-center flex-wrap"><h2 id="attendance-range-title" class="h6 m-0 font-weight-bold text-primary">{{ $usesScheduledDiary ? __('Dias previstos pelo horário') : __('Período de lançamento') }}</h2><a class="btn btn-sm btn-outline-primary mt-2 mt-md-0" href="{{ route('teacher-diaries.contents', [$schoolClass, $component, 'period' => $period->id, 'page' => $page]) }}"><i class="fas fa-book mr-1" aria-hidden="true"></i>{{ __('Conteúdos') }}</a></div>
        <div class="card-body">
            @if($usesScheduledDiary)
                <p class="mb-0 small text-muted">{{ $academicYear->school?->name }} · {{ $schoolClass->name }} · {{ $component->name }} · {{ $period->name }}{{ __('. As datas são definidas automaticamente pelo horário semanal da turma e pelos dias letivos do calendário.') }}</p>
                <p class="small text-muted mt-2 mb-0">{{ __('Lançamentos existentes fora do horário atual também aparecem para conferência. Para excluir uma frequência, selecione 0 aulas no dia e salve.') }}</p>
            @else
                <p class="small text-muted">{{ __('Esta turma não possui horário cadastrado para este componente. Escolha até 15 dias letivos para a folha de frequência.') }}</p>
                <form method="GET" action="{{ route('teacher-diaries.attendance', [$schoolClass, $component]) }}" class="row align-items-end"><input type="hidden" name="period" value="{{ $period->id }}"><div class="col-md-4 form-group mb-md-0"><label for="attendance_starts_at">{{ __('Início') }}</label><input id="attendance_starts_at" name="starts_at" type="date" min="{{ $diaryStartsAt->format('Y-m-d') }}" max="{{ $diaryEndsAt->format('Y-m-d') }}" value="{{ $startsAt?->format('Y-m-d') }}" class="form-control" required></div><div class="col-md-4 form-group mb-md-0"><label for="attendance_ends_at">{{ __('Fim') }}</label><input id="attendance_ends_at" name="ends_at" type="date" min="{{ $diaryStartsAt->format('Y-m-d') }}" max="{{ $diaryEndsAt->format('Y-m-d') }}" value="{{ $endsAt?->format('Y-m-d') }}" class="form-control" required></div><div class="col-md-4"><button class="btn btn-outline-primary" type="submit"><i class="fas fa-calendar-alt mr-1" aria-hidden="true"></i>{{ __('Atualizar folha') }}</button></div></form>
                @if($period->allow_diary_entries_outside_period)<p class="small text-info mb-0 mt-2"><i class="fas fa-info-circle mr-1" aria-hidden="true"></i>{{ __('A gestão autorizou lançamentos em dias letivos fora das datas deste período.') }}</p>@endif
            @endif
        </div>
    </section>

    <section class="card shadow mb-4" aria-labelledby="attendance-sheet-title">
        <div class="card-header py-3 d-flex justify-content-between align-items-center flex-wrap"><h2 id="attendance-sheet-title" class="h6 m-0 font-weight-bold text-primary">{{ __('Folha de frequência') }}</h2><span class="small text-muted">{{ __('Defina as aulas do componente em cada dia; as caixas surgem em seguida.') }}</span></div>
        <div class="card-body">
            @if ($days->isEmpty())
                <p class="mb-0">{{ __('Não há dias letivos neste intervalo.') }}</p>
            @else
                <form method="POST" action="{{ route('teacher-diaries.attendance.batch-update', [$schoolClass, $component]) }}" data-attendance-sheet>
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="academic_period_id" value="{{ $period->id }}">
                    @if($usesScheduledDiary)<input type="hidden" name="page" value="{{ $page }}">@foreach($days as $scheduledDay)<input type="hidden" name="scheduled_dates[]" value="{{ $scheduledDay->date->toDateString() }}">@endforeach @else<input type="hidden" name="starts_at" value="{{ $startsAt?->format('Y-m-d') }}"><input type="hidden" name="ends_at" value="{{ $endsAt?->format('Y-m-d') }}">@endif
                    <div class="mb-3">
                        <button type="button" class="btn btn-outline-primary btn-sm" data-all-present disabled aria-describedby="all-present-help"><i class="fas fa-check-double mr-1" aria-hidden="true"></i>{{ __('Todos presentes') }}</button>
                        <p id="all-present-help" class="small text-muted mt-2 mb-0">{{ __('Marca todas as presenças disponíveis nesta folha. Ajuste as faltas antes de salvar.') }}</p>
                        <span class="sr-only" role="status" aria-live="polite" data-all-present-status></span>
                    </div>
                    <div class="table-responsive sge-attendance-sheet-wrap" role="region" aria-label="{{ __('Tabela da folha de frequência') }}">
                        {{-- A chamada exibe todos os estudantes da turma, sem paginação de linhas. --}}
                        @php($componentName = $component->name)
                        <x-livewire-table per-page="0">
                        <table class="table table-bordered table-sm sge-attendance-sheet">
                            <thead><tr>
                                <th scope="col" class="sge-attendance-student-column">{{ __('Estudante') }}</th>
                                @foreach ($days as $day)
                                    @php($date = $day->date->toDateString())
                                        @php($record = $records->get($date))
                                        @php($content = $contents->get($date))
                                    <th scope="col" class="text-center sge-attendance-date-column">
                                        <span class="d-block">{{ $day->date->format('d/m') }}</span><span class="d-block small text-muted text-uppercase">{{ $day->date->translatedFormat('D') }}</span>
                                        @if($day->outside_current_schedule)<span class="d-block small text-warning">{{ __('Fora do horário atual') }}</span>@endif
                                        @if($content)<span class="d-block small text-success" title="{{ __('Conteúdo lançado') }}"><i class="fas fa-book" aria-hidden="true"></i><span class="sr-only">{{ __('Conteúdo lançado') }}</span></span>@else<span class="d-block small text-warning" title="{{ __('Conteúdo pendente') }}"><i class="fas fa-exclamation-circle" aria-hidden="true"></i><span class="sr-only">{{ __('Conteúdo pendente') }}</span></span>@endif
                                        @if($record?->updatedBy && $record->updated_by_person_id !== $assignment->teacher_person_id)<span class="d-block small text-warning" title="{{ __('Frequência alterada por') }} {{ $record->updatedBy->full_name }}"><i class="fas fa-user-shield" aria-hidden="true"></i><span class="sr-only">{{ __('Frequência alterada por') }} {{ $record->updatedBy->full_name }}</span></span>@endif
                                        <label class="sr-only" for="lesson_count_{{ $date }}">{{ __('Aulas de') }} {{ $componentName }} {{ __('em') }} {{ $day->date->format('d/m/Y') }}</label>
                                        <select id="lesson_count_{{ $date }}" name="lesson_counts[{{ $date }}]" class="form-control form-control-sm mt-1" data-lesson-count data-date="{{ $date }}">
                                            @php($maxLessons = $usesScheduledDiary ? $day->scheduled_lessons : 24)
                                            @for ($count = 0; $count <= $maxLessons; $count++)<option value="{{ $count }}" @selected((int) old('lesson_counts.'.$date, $record?->lesson_count ?? 0) === $count)>{{ $count }} {{ __('aula(s)') }}</option>@endfor
                                        </select>
                                    </th>
                                @endforeach
                            </tr></thead>
                            <tbody>
                                @forelse ($enrollments as $enrollment)
                                    @php($enrollmentLocked = ! $enrollment->isActive())
                                    <tr>
                                        <th scope="row" class="sge-attendance-student-column">
                                            {{ $enrollment->student?->full_name }}
                                            @if ($enrollmentLocked)
                                                <span class="badge badge-secondary ml-1">{{ __($enrollment->statusLabel()) }}</span>
                                            @endif
                                        </th>
                                        @foreach ($days as $day)
                                            @php($date = $day->date->toDateString())
                                            @php($record = $records->get($date))
                                            @if (!$enrollment->includesAttendanceDate($day->date))
                                                <td class="text-center small text-muted">{{ __('Fora do período da matrícula') }}</td>
                                                @continue
                                            @endif
                                            @php($entry = $record?->entries->firstWhere('student_enrollment_id', $enrollment->id))
                                            @php($presence = old('attendance.'.$date.'.'.$enrollment->id, $entry?->lesson_presence ?? []))
                                            @php($unrecorded = ! $entry && $record?->needsAttendanceConfirmation($enrollment))
                                            @php($justified = ($justifications->where('student_enrollment_id', $enrollment->id))->contains(fn ($justification) => $justification->appliesTo($date)))
                                            <td class="text-center {{ $justified ? 'sge-attendance-justified' : '' }}" data-attendance-cell data-date="{{ $date }}">
                                                @if($unrecorded)
                                                    <span class="d-block small text-muted">{{ __('Sem lançamento') }}</span>
                                                    @unless($enrollmentLocked)
                                                        <label class="small"><input type="checkbox" data-confirm-attendance name="resolve_unrecorded[{{ $date }}][{{ $enrollment->id }}]" value="1" @checked(old('resolve_unrecorded.'.$date.'.'.$enrollment->id))> {{ __('Registrar frequência deste dia') }}</label>
                                                    @endunless
                                                @endif
                                                <div class="sge-attendance-checks" role="group" aria-label="{{ __('Presenças de') }} {{ $enrollment->student?->full_name }} {{ __('em') }} {{ $day->date->format('d/m/Y') }}">
                                                    @for ($lesson = 1; $lesson <= 24; $lesson++)
                                                        @php($isPresent = array_is_list((array) $presence) ? (bool) data_get($presence, $lesson - 1, false) : (bool) data_get($presence, $lesson, false))
                                                        <span data-lesson-checkbox="{{ $lesson }}">
                                                            <input id="attendance_{{ $date }}_{{ $enrollment->id }}_{{ $lesson }}" name="attendance[{{ $date }}][{{ $enrollment->id }}][{{ $lesson }}]" type="checkbox" value="1" data-locked="{{ $enrollmentLocked ? '1' : '0' }}" @checked($isPresent) @disabled($enrollmentLocked)>
                                                            <label for="attendance_{{ $date }}_{{ $enrollment->id }}_{{ $lesson }}" title="{{ __('Aula') }} {{ $lesson }}"><span class="sr-only">{{ __('Presente na aula') }} {{ $lesson }}</span>{{ $lesson }}</label>
                                                        </span>
                                                    @endfor
                                                </div>
                                                @if ($justified)<span class="sr-only">{{ __('Há justificativa de ausência neste dia.') }}</span><i class="fas fa-notes-medical text-success small" aria-hidden="true"></i>@endif
                                            </td>
                                        @endforeach
                                    </tr>
                                @empty
                                    <tr><td colspan="{{ $days->count() + 1 }}">{{ __('Nenhum estudante com matrícula ativa nesta turma e matriz.') }}</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                        </x-livewire-table>
                    </div>
                    <div class="d-flex justify-content-between align-items-center flex-wrap mt-3"><p class="small text-muted mb-2 mr-3">{{ __('A folha começa em') }} <strong>{{ __('0 aulas') }}</strong>. {{ $usesScheduledDiary ? __('A quantidade máxima segue o horário da turma.') : __('Informe a quantidade de aulas realizadas em cada dia.') }} {{ __('O ícone de livro indica que o conteúdo daquele dia foi lançado.') }}</p><button class="btn btn-primary mb-2" type="submit" @disabled($enrollments->isEmpty())><i class="fas fa-save mr-1" aria-hidden="true"></i>{{ __('Salvar frequências') }}</button></div>
                </form>
            @endif
        </div>
    </section>
    @if($usesScheduledDiary && $totalPages > 1)<nav class="d-flex justify-content-between align-items-center" aria-label="{{ __('Navegação dos dias previstos') }}">@if($page > 1)<a class="btn btn-outline-secondary btn-sm" href="{{ route('teacher-diaries.attendance', [$schoolClass, $component, 'period' => $period->id, 'page' => $page - 1]) }}"><i class="fas fa-arrow-left mr-1" aria-hidden="true"></i>{{ __('Anteriores') }}</a>@else<span></span>@endif<span class="small text-muted">{{ __('Página') }} {{ $page }} {{ __('de') }} {{ $totalPages }} · {{ $scheduledDayCount }} {{ __('dias previstos') }}</span>@if($page < $totalPages)<a class="btn btn-outline-secondary btn-sm" href="{{ route('teacher-diaries.attendance', [$schoolClass, $component, 'period' => $period->id, 'page' => $page + 1]) }}">{{ __('Próximos') }}<i class="fas fa-arrow-right ml-1" aria-hidden="true"></i></a>@endif</nav>@endif
@endsection

@push('scripts')
    <script>
        document.querySelectorAll('[data-attendance-sheet]').forEach((form) => {
            const allPresentButton = form.querySelector('[data-all-present]');
            const availableChecks = () => Array.from(form.querySelectorAll('[data-lesson-checkbox] input[type="checkbox"]'))
                .filter((input) => !input.disabled && !input.closest('[data-lesson-checkbox]').hidden);
            allPresentButton.addEventListener('click', () => {
                availableChecks().forEach((input) => {
                    input.checked = true;
                    input.dispatchEvent(new Event('change', { bubbles: true }));
                });
                form.querySelector('[data-all-present-status]').textContent = @json(__('Presenças marcadas. Confira as faltas e salve as frequências.'));
            });
            const syncDate = (date) => {
                const lessonCount = Number(form.querySelector(`[data-lesson-count][data-date="${date}"]`).value);
                form.querySelectorAll(`[data-attendance-cell][data-date="${date}"]`).forEach((cell) => {
                    const confirmation = cell.querySelector('[data-confirm-attendance]');
                    cell.querySelectorAll('[data-lesson-checkbox]').forEach((lesson) => {
                        const visible = Number(lesson.dataset.lessonCheckbox) <= lessonCount;
                        lesson.hidden = !visible;
                        const input = lesson.querySelector('input');
                        input.disabled = !visible || input.dataset.locked === '1' || (confirmation && !confirmation.checked);
                    });
                });
                allPresentButton.disabled = availableChecks().length === 0;
            };
            form.querySelectorAll('[data-confirm-attendance]').forEach((field) => {
                field.addEventListener('change', () => syncDate(field.closest('[data-attendance-cell]').dataset.date));
            });
            form.querySelectorAll('[data-lesson-count]').forEach((field) => {
                field.addEventListener('change', () => syncDate(field.dataset.date));
                syncDate(field.dataset.date);
            });
        });
    </script>
@endpush
