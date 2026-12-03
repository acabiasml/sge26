@php
    $isCentral = $mode === 'admin';
    $isWidget = $mode === 'widget';
    $prefix = $isCentral ? 'support.admin.' : 'support.user.';
    $chatId = 'support-'.$mode;
    $extensions = array_map(fn ($extension) => '.'.$extension, \App\Models\SupportAttachment::EXTENSIONS);
@endphp

<div class="support-chat support-chat--{{ $mode }}" data-support-chat="{{ $mode }}"
    data-base="{{ route($prefix.'index') }}" data-labels="{{ json_encode(__('support.ui'), JSON_THROW_ON_ERROR) }}"
    data-initial-conversation="{{ $conversation->id ?? '' }}" data-max-files="{{ \App\Models\SupportAttachment::MAX_FILES }}"
    data-max-bytes="{{ \App\Models\SupportAttachment::MAX_KILOBYTES * 1024 }}"
    data-view="{{ $isCentral ? 'list' : 'choose' }}" data-no-failure-monitor>
    @if ($isWidget)
        <button type="button" class="support-chat-launcher" data-action="toggle" aria-label="{{ __('support.launcher') }}"
            aria-controls="{{ $chatId }}-panel" aria-expanded="false">
            <i class="fas fa-comment-dots" aria-hidden="true"></i>
            <span>{{ __('support.launcher') }}</span>
        </button>
    @endif

    <section class="support-chat-panel" id="{{ $chatId }}-panel"
        aria-label="{{ __($isCentral ? 'support.center' : 'support.team') }}" @if ($isWidget) hidden @endif>
        @unless ($isCentral)
            <header class="support-chat-banner">
                <span class="support-chat-emblem" aria-hidden="true"><i class="fas fa-headset"></i></span>
                <div>
                    <h2>{{ __('support.team') }}</h2>
                    <span class="support-chat-presence" data-presence role="status">{{ __('support.ui.checking') }}</span>
                </div>
                @if ($isWidget)
                    <button type="button" class="support-chat-icon ml-auto" data-action="toggle" aria-label="{{ __('Fechar') }}">
                        <i class="fas fa-times" aria-hidden="true"></i>
                    </button>
                @endif
            </header>
        @endunless

        <p class="support-chat-feedback" data-sync-error role="status" hidden></p>

        <div class="support-chat-layout">
            <section class="support-chat-inbox" aria-labelledby="{{ $chatId }}-inbox-title">
                <div class="support-chat-inbox-header">
                    <h2 id="{{ $chatId }}-inbox-title" tabindex="-1">{{ __($isCentral ? 'support.queue' : 'support.previous') }}</h2>
                    @unless ($isCentral)
                        <button type="button" class="support-chat-icon" data-action="new" title="{{ __('support.new') }}" aria-label="{{ __('support.new') }}">
                            <i class="fas fa-plus" aria-hidden="true"></i>
                        </button>
                    @endunless
                </div>
                @if ($isCentral)
                    <div class="support-chat-filters">
                        <label class="sr-only" for="{{ $chatId }}-search">{{ __('support.search') }}</label>
                        <input class="form-control" type="search" id="{{ $chatId }}-search" maxlength="120"
                            placeholder="{{ __('support.search') }}" data-search>
                        <label class="sr-only" for="{{ $chatId }}-filter">{{ __('support.filter') }}</label>
                        <select class="form-control" id="{{ $chatId }}-filter" data-filter>
                            <option value="">{{ __('support.all') }}</option>
                            <option value="open">{{ __('support.open_only') }}</option>
                            <option value="waiting" @selected(($initialStatus ?? null) === 'waiting')>{{ __('dashboard.only_waiting_support') }}</option>
                            <option value="closed">{{ __('support.closed_only') }}</option>
                        </select>
                    </div>
                @endif

                <p class="support-chat-inbox-note" data-inbox-note role="status">{{ __('support.ui.loading') }}</p>
                <ul class="support-chat-list" data-conversations></ul>
                <div class="support-chat-pagination" data-pagination hidden>
                    <button type="button" class="btn btn-sm btn-outline-primary" data-action="previous-page">{{ __('Anterior') }}</button>
                    <span data-page></span>
                    <button type="button" class="btn btn-sm btn-outline-primary" data-action="next-page">{{ __('Próxima') }}</button>
                </div>
            </section>

            <div class="support-chat-main">
                <section class="support-chat-welcome" data-welcome>
                    <span class="support-chat-welcome-icon" aria-hidden="true"><i class="far fa-comments"></i></span>
                    <h2 tabindex="-1">{{ __($isCentral ? 'support.choose_thread' : 'support.choose') }}</h2>
                    @unless ($isCentral)
                        <div class="support-chat-choices">
                            <button type="button" class="btn btn-primary" data-action="new">
                                <i class="fas fa-plus" aria-hidden="true"></i> {{ __('support.new') }}
                            </button>
                            <button type="button" class="btn btn-outline-primary" data-action="list">{{ __('support.continue') }}</button>
                        </div>
                    @endunless
                </section>

                <section class="support-chat-thread" data-thread hidden>
                    <header class="support-chat-thread-header">
                        <button type="button" class="support-chat-icon support-chat-back" data-action="list"
                            aria-label="{{ __('support.back') }}" title="{{ __('support.back') }}">
                            <i class="fas fa-arrow-left" aria-hidden="true"></i>
                        </button>
                        <div class="support-chat-thread-identity">
                            <h2 data-subject tabindex="-1"></h2>
                            <p data-context hidden></p>
                        </div>
                        @if ($isCentral)
                            <button type="button" class="btn btn-sm btn-outline-primary ml-auto" data-action="status" hidden></button>
                        @endif
                    </header>

                    <div class="support-chat-scroll" data-scroll tabindex="0" aria-label="{{ __('support.history') }}" hidden>
                        <button type="button" class="btn btn-sm btn-outline-primary support-chat-older" data-action="older" hidden>
                            {{ __('support.older') }}
                        </button>
                        <ol class="support-chat-timeline" data-timeline></ol>
                    </div>
                    <p class="support-chat-feedback" data-closed-note hidden>{{ __('support.ui.closed_notice') }}</p>
                    <p class="support-chat-feedback" data-action-error role="alert" hidden></p>
                    <form class="support-chat-composer" data-composer data-no-loading="true" hidden>
                        @unless ($isCentral)
                            <label data-subject-field class="support-chat-subject-field" for="{{ $chatId }}-subject" hidden>
                                {{ __('support.subject') }}
                                <input class="form-control" type="text" id="{{ $chatId }}-subject" name="subject"
                                    maxlength="120" placeholder="{{ __('support.subject_hint') }}">
                            </label>
                        @endunless
                        <ul class="support-chat-file-list" data-files aria-label="{{ __('support.attachment') }}" hidden></ul>
                        <div class="support-chat-compose-row">
                            <input type="file" data-file-input multiple accept="{{ implode(',', $extensions) }}" hidden>
                            <button type="button" class="support-chat-icon support-chat-attach" data-action="attach"
                                aria-label="{{ __('support.attach') }}" title="{{ __('support.attach') }}"
                                aria-describedby="{{ $chatId }}-file-hint">
                                <i class="fas fa-paperclip" aria-hidden="true"></i>
                            </button>
                            <span class="sr-only" id="{{ $chatId }}-file-hint">{{ __('support.file_hint') }}</span>
                            <label class="sr-only" for="{{ $chatId }}-message">{{ __('support.message') }}</label>
                            <textarea class="form-control" id="{{ $chatId }}-message" name="body" rows="2"
                                maxlength="5000" placeholder="{{ __('support.message_hint') }}" required></textarea>
                            <button type="submit" class="btn btn-primary support-chat-send" aria-label="{{ __('support.send_reply') }}">
                                <i class="fas fa-paper-plane" aria-hidden="true"></i>
                                <span>{{ __('support.send') }}</span>
                            </button>
                        </div>
                    </form>
                </section>
            </div>
        </div>
    </section>
    <div class="sr-only" data-announcement role="status" aria-atomic="true"></div>
</div>
