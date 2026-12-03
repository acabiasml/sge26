<div class="modal fade" id="alertsCenter" tabindex="-1" role="dialog" aria-labelledby="alertsCenterTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable sge-alert-center-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <div><h2 class="modal-title h5" id="alertsCenterTitle">{{ __('navigation.alerts') }} <span class="sge-alert-panel-count" data-alerts-count="{{ $topbarAlertCount }}">{{ $topbarAlertCount }}</span></h2>
                    <p class="text-muted small mb-0 mt-2">{{ __('alerts.preview_hint') }}</p></div>
                <button type="button" class="close" data-dismiss="modal" aria-label="{{ __('alerts.close') }}"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body sge-alert-center-list">
                <section data-support-alerts="{{ route('support.user.notifications') }}" aria-labelledby="support-alerts-title" hidden>
                    <h3 class="support-alerts-heading" id="support-alerts-title">{{ __('support.notifications') }}</h3>
                    <ul class="support-alerts-list" data-support-shortcuts></ul>
                </section>
@foreach ($topbarAnnouncements as $announcement)
    @include('layouts.partials.alert-entry', [
        'modalId' => 'announcement-alert-'.$announcement->id,
        'alertTitle' => $announcement->title,
        'alertContext' => $announcement->school?->name ?? __('navigation.global'),
        'alertBody' => $announcement->body,
        'alertDate' => $announcement->starts_at,
        'alertAuthor' => null,
        'alertUrl' => null,
        'announcement' => $announcement,
    ])
@endforeach
@foreach ($topbarDiaryAlerts as $alert)
    @include('layouts.partials.alert-entry', [
        'modalId' => 'diary-alert-'.$alert->id,
        'alertTitle' => __('navigation.management_alert', ['component' => $alert->component?->name]),
        'alertContext' => collect([$alert->schoolClass?->name, $alert->period?->name])->filter()->join(' · '),
        'alertBody' => $alert->message,
        'alertDate' => $alert->created_at,
        'alertAuthor' => $alert->fromPerson?->full_name,
        'announcement' => null,
        'alertUrl' => route('teacher-diaries.show', [$alert->schoolClass, $alert->component, 'period' => $alert->academic_period_id]),
        'alertSeenUrl' => route('teacher-diaries.alerts.dismiss', $alert),
    ])
@endforeach
                <div class="sge-alert-panel-empty" data-alerts-empty @if ($topbarAlertCount > 0) hidden @endif>
                    <i class="far fa-bell" aria-hidden="true"></i><p>{{ __('navigation.no_active_announcement') }}</p>
                </div>
            </div>
            <div class="modal-footer">
                <a class="btn btn-outline-primary mr-auto" href="{{ route('announcements.received') }}">{{ __('dashboard.view_announcements') }}</a>
                <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">{{ __('alerts.close') }}</button>
            </div>
        </div>
    </div>
</div>
