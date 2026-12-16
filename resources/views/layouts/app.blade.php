<!DOCTYPE html>
<html data-theme="{{ auth()->user()->interfaceTheme() }}" lang="{{ app()->getLocale() === 'it' ? 'it' : 'pt-BR' }}">

<head>
    <meta charset="utf-8">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">

    <title>{{ config('app.name', 'Beabá') }} - @yield('title', __('navigation.home'))</title>
    <script src="{{ asset('template/js/sge-system-theme.js') }}?v={{ filemtime(public_path('template/js/sge-system-theme.js')) }}"></script>
    <script src="{{ asset('template/js/sge-sidebar.js') }}?v={{ filemtime(public_path('template/js/sge-sidebar.js')) }}"></script>
    <link rel="icon" type="image/png" href="{{ asset('favicon.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">

    <link href="{{ asset('template/vendor/fontawesome-free/css/all.min.css') }}" rel="stylesheet" type="text/css">
    <link rel="preload" href="{{ asset('template/fonts/atkinson-hyperlegible-next/atkinson-hyperlegible-next-latin.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link href="{{ asset('template/css/sb-admin-2.min.css') }}" rel="stylesheet">
    @include('layouts.partials.table-styles')
    <link href="{{ asset('template/css/sge-brand.css') }}?v={{ filemtime(public_path('template/css/sge-brand.css')) }}" rel="stylesheet">
    <link href="{{ asset('template/css/sge-govbr.css') }}?v={{ filemtime(public_path('template/css/sge-govbr.css')) }}" rel="stylesheet">
    <link href="{{ asset('template/css/sge-aurora.css') }}?v={{ filemtime(public_path('template/css/sge-aurora.css')) }}" rel="stylesheet">
    <link href="{{ asset('template/css/sge-beathema.css') }}?v={{ filemtime(public_path('template/css/sge-beathema.css')) }}" rel="stylesheet">
    <link href="{{ asset('template/css/sge-brand-themes.css') }}?v={{ filemtime(public_path('template/css/sge-brand-themes.css')) }}" rel="stylesheet">
    <link href="{{ asset('template/css/sge-navigation.css') }}?v={{ filemtime(public_path('template/css/sge-navigation.css')) }}" rel="stylesheet">
    <link href="{{ asset('template/css/sge-alerts.css') }}?v={{ filemtime(public_path('template/css/sge-alerts.css')) }}" rel="stylesheet">
    <link href="{{ asset('template/css/sge-system-theme.css') }}?v={{ filemtime(public_path('template/css/sge-system-theme.css')) }}" rel="stylesheet">
    <link href="{{ asset('template/css/sge-theme-identities.css') }}?v={{ filemtime(public_path('template/css/sge-theme-identities.css')) }}" rel="stylesheet">
    <link href="{{ asset('template/css/sge-desktop-themes.css') }}?v={{ filemtime(public_path('template/css/sge-desktop-themes.css')) }}" rel="stylesheet">
    <link href="{{ asset('template/css/sge-section-tabs.css') }}?v={{ filemtime(public_path('template/css/sge-section-tabs.css')) }}" rel="stylesheet">
    <link href="{{ asset('template/css/sge-actions.css') }}?v={{ filemtime(public_path('template/css/sge-actions.css')) }}" rel="stylesheet">
    <link href="{{ asset('template/css/sge-support-chat.css') }}?v={{ filemtime(public_path('template/css/sge-support-chat.css')) }}" rel="stylesheet">
    @livewireStyles
    @stack('styles')
</head>

<body id="page-top">
    <a class="sge-skip-link" href="#main-content">{{ __('navigation.skip') }}</a>
    <div id="wrapper">
        <div class="sge-sidebar-shell">
        <nav class="navbar-nav bg-gradient-primary sidebar sidebar-dark accordion" id="accordionSidebar" aria-label="{{ __('navigation.main_menu') }}">
            <div class="sge-sidebar-header">
                <a id="sidebarBrandLink" class="sidebar-brand" href="{{ route('dashboard') }}"
                    aria-label="Beabá · {{ __('navigation.home') }}" @if (request()->routeIs('dashboard')) aria-current="page" @endif>
                    <span class="sge-sidebar-logo">
                        <img src="{{ asset('brand/logo.png') }}" width="642" height="840" alt="" decoding="async">
                    </span>
                    <span class="sge-sidebar-name">Beabá</span>
                </a>
                <button id="sidebarCloseControl" class="btn sge-sidebar-close d-lg-none" type="button" aria-label="{{ __('navigation.close_sidebar') }}">
                    <i class="fas fa-times" aria-hidden="true"></i>
                </button>
            </div>

            <div class="sge-sidebar-items">
            <div class="sge-sidebar-links">
            @php
                $currentUser = auth()->user();
                $canManageSchools = $currentUser->canManageSchools();
                $canManagePeople = $currentUser->canManagePeople();
                $hasTeachingArea = $currentUser->hasActiveRole(\App\Models\PersonSchoolRole::ROLE_TEACHER) || $currentUser->hasTeachingDiaries();
                $hasStudentArea = $currentUser->hasStudentMap();
                $routePerson = request()->route('person');
                $routePersonId = $routePerson instanceof \App\Models\Person ? $routePerson->id : (is_numeric($routePerson) ? (int) $routePerson : null);
                $studentLifeActive = request()->routeIs('people.student-map.show') || request()->routeIs('people.histories.*');
                $ownStudentLifeActive = $studentLifeActive && $routePersonId === $currentUser->person_id;
                $peopleRegistryActive = request()->routeIs('people.index')
                    || request()->routeIs('people.create')
                    || request()->routeIs('people.store')
                    || request()->routeIs('people.show')
                    || request()->routeIs('people.edit')
                    || request()->routeIs('people.update')
                    || request()->routeIs('people.contacts.*')
                    || request()->routeIs('people.roles.*');
                $personalMenuActive = request()->routeIs('profile.*', 'student-diaries.*', 'teacher-schedules.*', 'dashboard.calendar') || $ownStudentLifeActive;
                $schoolManagementActive = request()->routeIs('management-substitutions.*', 'technical-programs.*', 'courses.*', 'free-courses.*', 'free-course-certificates.*', 'credential-archive.*') || request()->routeIs('schools.*') || request()->routeIs('academic-years.*') || $peopleRegistryActive;
                $academicRoutineActive = request()->routeIs('enrollments.*') || request()->routeIs('classes.enrollments.*') || request()->routeIs('attendance-justifications.*') || request()->routeIs('teacher-diaries.*') || request()->routeIs('student-histories.*') || ($studentLifeActive && ! $ownStudentLifeActive);
                $archiveMenuActive = request()->routeIs('school-archive.*', 'credential-registry.*', 'institutional-records.*');
                $documentsMenuActive = request()->routeIs('document-signatures.*') || request()->routeIs('document-issuance.*') || request()->routeIs('official-documents.*') || request()->routeIs('documents.verify', 'documents.verify.*');
            @endphp

            <div class="sidebar-heading">{{ __('navigation.my_space') }}</div>

            <div class="nav-item {{ $personalMenuActive ? 'active' : '' }}">
                <a class="nav-link {{ $personalMenuActive ? '' : 'collapsed' }}" href="#" data-toggle="collapse" data-target="#collapsePersonal"
                    aria-expanded="{{ $personalMenuActive ? 'true' : 'false' }}" aria-controls="collapsePersonal">
                    <i class="fas fa-fw fa-user-circle" aria-hidden="true"></i>
                    <span>{{ __('navigation.my_area') }}</span>
                </a>
                <div id="collapsePersonal" class="collapse {{ $personalMenuActive ? 'show' : '' }}" aria-labelledby="headingPersonal" data-parent="#accordionSidebar">
                    <div class="bg-white py-2 collapse-inner rounded">
                        <a class="collapse-item {{ request()->routeIs('profile.*') ? 'active' : '' }}" href="{{ route('profile.edit') }}">
                            <i class="fas fa-id-card" aria-hidden="true"></i>
                            <span>{{ __('navigation.my_profile') }}</span>
                        </a>
                        <a class="collapse-item {{ request()->routeIs('dashboard.calendar') ? 'active' : '' }}" href="{{ route('dashboard.calendar') }}">
                            <i class="fas fa-calendar-alt" aria-hidden="true"></i>
                            <span>{{ __('navigation.school_calendar') }}</span>
                        </a>
                        @if ($hasTeachingArea)
                            <a class="collapse-item {{ request()->routeIs('teacher-schedules.*') ? 'active' : '' }}" href="{{ route('teacher-schedules.index') }}">
                                <i class="fas fa-clock" aria-hidden="true"></i>
                                <span>{{ __('navigation.my_schedules') }}</span>
                            </a>
                        @endif
                        @if ($hasStudentArea)
                            <a class="collapse-item {{ request()->routeIs('student-diaries.*') ? 'active' : '' }}" href="{{ route('student-diaries.index') }}">
                                <i class="fas fa-book-reader" aria-hidden="true"></i>
                                <span>{{ __('navigation.my_diary') }}</span>
                            </a>
                            <a class="collapse-item {{ $ownStudentLifeActive ? 'active' : '' }}" href="{{ route('people.student-map.show', $currentUser->person_id) }}">
                                <i class="fas fa-map-marked-alt" aria-hidden="true"></i>
                                <span>{{ __('navigation.my_school_life') }}</span>
                            </a>
                        @endif
                    </div>
                </div>
            </div>

            @if ($canManageSchools || $canManagePeople)
                <div class="sidebar-heading">{{ __('navigation.school_management') }}</div>

                <div class="nav-item {{ $schoolManagementActive ? 'active' : '' }}">
                    <a class="nav-link {{ $schoolManagementActive ? '' : 'collapsed' }}" href="#" data-toggle="collapse" data-target="#collapseSchoolManagement"
                        aria-expanded="{{ $schoolManagementActive ? 'true' : 'false' }}" aria-controls="collapseSchoolManagement">
                        <i class="fas fa-fw fa-school" aria-hidden="true"></i>
                        <span>{{ __('navigation.basic_records') }}</span>
                    </a>
                    <div id="collapseSchoolManagement" class="collapse {{ $schoolManagementActive ? 'show' : '' }}" aria-labelledby="headingSchoolManagement" data-parent="#accordionSidebar">
                        <div class="bg-white py-2 collapse-inner rounded">
                            @if ($canManageSchools || $canManagePeople)
                                <a class="collapse-item {{ request()->routeIs('schools.*') || request()->routeIs('academic-years.*') ? 'active' : '' }}" href="{{ route('schools.index') }}">
                                    <i class="fas fa-building" aria-hidden="true"></i>
                                    <span>{{ __('navigation.schools_years') }}</span>
                                </a>
                            @endif
                            @if ($canManagePeople)
                                <a class="collapse-item {{ request()->routeIs('technical-programs.*', 'courses.*', 'free-courses.*', 'free-course-certificates.*', 'credential-archive.*') ? 'active' : '' }}" href="{{ route('courses.index') }}">
                                    <i class="fas fa-graduation-cap" aria-hidden="true"></i>
                                    <span>{{ __('navigation.courses') }}</span>
                                </a>
                                <a class="collapse-item {{ $peopleRegistryActive ? 'active' : '' }}" href="{{ route('people.index') }}">
                                    <i class="fas fa-users" aria-hidden="true"></i>
                                    <span>{{ __('navigation.people') }}</span>
                                </a>
                                <a class="collapse-item {{ request()->routeIs('management-substitutions.*') ? 'active' : '' }}" href="{{ route('management-substitutions.index') }}"><i class="fas fa-user-clock" aria-hidden="true"></i><span>{{ __('Substituições na gestão') }}</span></a>
                            @endif
                        </div>
                    </div>
                </div>
                @if ($canManagePeople)
                    <div class="nav-item {{ request()->routeIs('data-quality.*') ? 'active' : '' }}">
                        <a class="nav-link" href="{{ route('data-quality.index') }}" @if(request()->routeIs('data-quality.*')) aria-current="page" @endif>
                            <i class="fas fa-fw fa-clipboard-check" aria-hidden="true"></i>
                            <span>{{ __('navigation.compliance') }}</span>
                        </a>
                    </div>
                @endif
            @endif

            @if ($hasTeachingArea && ! $canManagePeople)
                <div class="nav-item {{ request()->routeIs('teacher-diaries.*') ? 'active' : '' }}">
                    <a class="nav-link" href="{{ route('teacher-diaries.index') }}">
                        <i class="fas fa-fw fa-book" aria-hidden="true"></i>
                        <span>{{ __('navigation.diaries') }}</span>
                    </a>
                </div>
            @endif

            @if ($canManagePeople)
                <div class="sidebar-heading">{{ __('navigation.academic_routine') }}</div>

                <div class="nav-item {{ $academicRoutineActive ? 'active' : '' }}">
                    <a class="nav-link {{ $academicRoutineActive ? '' : 'collapsed' }}" href="#" data-toggle="collapse" data-target="#collapseAcademicRoutine"
                        aria-expanded="{{ $academicRoutineActive ? 'true' : 'false' }}" aria-controls="collapseAcademicRoutine">
                        <i class="fas fa-fw fa-book-open" aria-hidden="true"></i>
                        <span>{{ __('navigation.academic_routine') }}</span>
                    </a>
                    <div id="collapseAcademicRoutine" class="collapse {{ $academicRoutineActive ? 'show' : '' }}" aria-labelledby="headingAcademicRoutine" data-parent="#accordionSidebar">
                        <div class="bg-white py-2 collapse-inner rounded">
                            @if ($canManagePeople)
                                <a class="collapse-item {{ request()->routeIs('enrollments.*') || request()->routeIs('classes.enrollments.*') ? 'active' : '' }}" href="{{ route('enrollments.index') }}">
                                    <i class="fas fa-user-graduate" aria-hidden="true"></i>
                                    <span>{{ __('navigation.enrollments') }}</span>
                                </a>
                                @if ($studentLifeActive && ! $ownStudentLifeActive && request()->route('person'))
                                    <a class="collapse-item active" href="{{ route('people.student-map.show', request()->route('person')) }}">
                                        <i class="fas fa-map-marked-alt" aria-hidden="true"></i>
                                        <span>{{ __('navigation.school_life') }}</span>
                                    </a>
                                @endif
                                <a class="collapse-item {{ request()->routeIs('attendance-justifications.*') ? 'active' : '' }}" href="{{ route('attendance-justifications.index') }}">
                                    <i class="fas fa-notes-medical" aria-hidden="true"></i>
                                    <span>{{ __('navigation.absence_justifications') }}</span>
                                </a>
                            @endif
                            <a class="collapse-item {{ request()->routeIs('student-histories.*') ? 'active' : '' }}" href="{{ route('student-histories.index') }}">
                                <i class="fas fa-history" aria-hidden="true"></i>
                                <span>{{ __('navigation.school_histories') }}</span>
                            </a>
                            <a class="collapse-item {{ request()->routeIs('teacher-diaries.*') ? 'active' : '' }}" href="{{ route('teacher-diaries.index') }}">
                                <i class="fas fa-book" aria-hidden="true"></i>
                                <span>{{ __('navigation.diary_management') }}</span>
                            </a>
                        </div>
                    </div>
                </div>
            @endif

            <div class="sidebar-heading">{{ __('navigation.documents') }}</div>

            <div class="nav-item {{ $documentsMenuActive ? 'active' : '' }}">
                <a class="nav-link {{ $documentsMenuActive ? '' : 'collapsed' }}" href="#" data-toggle="collapse" data-target="#collapseDocuments"
                    aria-expanded="{{ $documentsMenuActive ? 'true' : 'false' }}" aria-controls="collapseDocuments">
                    <i class="fas fa-fw fa-file-alt" aria-hidden="true"></i>
                    <span>{{ __('navigation.documents') }}</span>
                </a>
                <div id="collapseDocuments" class="collapse {{ $documentsMenuActive ? 'show' : '' }}" aria-labelledby="headingDocuments" data-parent="#accordionSidebar">
                    <div class="bg-white py-2 collapse-inner rounded">
                        <h6 class="collapse-header">{{ __('dashboard.issue_documents') }}</h6>
                        <a class="collapse-item {{ request()->routeIs('document-issuance.*') ? 'active' : '' }}" href="{{ route('document-issuance.index') }}">
                            <i class="fas fa-print" aria-hidden="true"></i>
                            <span>{{ __('navigation.issuance_center') }}</span>
                        </a>

                        <h6 class="collapse-header">{{ __('dashboard.sign_documents') }}</h6>
                        <a class="collapse-item {{ request()->routeIs('document-signatures.*') ? 'active' : '' }}" href="{{ route('document-signatures.index') }}"><i class="fas fa-signature" aria-hidden="true"></i><span>{{ __('Assinaturas digitais') }}</span></a>

                        <h6 class="collapse-header">{{ __('dashboard.consult_documents') }}</h6>
                        @if ($hasStudentArea)
                            <a class="collapse-item" href="{{ route('people.student-map.show', $currentUser->person_id) }}#section-documentos">
                                <i class="fas fa-folder-open" aria-hidden="true"></i><span>{{ __('dashboard.personal_documents') }}</span>
                            </a>
                        @endif
                        <a class="collapse-item {{ request()->routeIs('official-documents.*') ? 'active' : '' }}" href="{{ route('official-documents.create') }}">
                            <i class="fas fa-file-signature" aria-hidden="true"></i><span>{{ __('Documentos oficiais') }}</span>
                        </a>
                        <a class="collapse-item {{ request()->routeIs('documents.verify', 'documents.verify.*') ? 'active' : '' }}" href="{{ route('documents.verify.form') }}">
                            <i class="fas fa-certificate" aria-hidden="true"></i>
                            <span>{{ __('navigation.verify_authenticity') }}</span>
                        </a>
                    </div>
                </div>
            </div>

            @if ($canManagePeople)
                <div class="nav-item {{ $archiveMenuActive ? 'active' : '' }}">
                    <a class="nav-link {{ $archiveMenuActive ? '' : 'collapsed' }}" id="headingSchoolArchive" href="#collapseSchoolArchive" data-toggle="collapse" role="button" aria-expanded="{{ $archiveMenuActive ? 'true' : 'false' }}" aria-controls="collapseSchoolArchive">
                        <i class="fas fa-fw fa-archive" aria-hidden="true"></i><span>{{ __('Secretaria Escolar') }}</span>
                    </a>
                    <div id="collapseSchoolArchive" class="collapse {{ $archiveMenuActive ? 'show' : '' }}" aria-labelledby="headingSchoolArchive" data-parent="#accordionSidebar">
                        <div class="bg-white py-2 collapse-inner rounded">
                            <a class="collapse-item {{ request()->routeIs('school-archive.*') && ! request()->routeIs('school-archive.community') ? 'active' : '' }}" href="{{ route('school-archive.schools') }}"><i class="fas fa-folder-open" aria-hidden="true"></i><span>{{ __('Painel e arquivo') }}</span></a>
                            <a class="collapse-item {{ request()->routeIs('credential-registry.*', 'institutional-records.*') ? 'active' : '' }}" href="{{ route('credential-registry.index') }}"><i class="fas fa-book" aria-hidden="true"></i><span>{{ __('Livros de escrituração') }}</span></a>
                            <a class="collapse-item {{ request()->routeIs('school-archive.community') ? 'active' : '' }}" href="{{ route('school-archive.community') }}"><i class="fas fa-building" aria-hidden="true"></i><span>{{ __('Consulta institucional') }}</span></a>
                        </div>
                    </div>
                </div>
            @elseif ($currentUser->visibleSchoolIds() !== [])
                <div class="nav-item {{ request()->routeIs('school-archive.community') ? 'active' : '' }}">
                    <a class="nav-link" href="{{ route('school-archive.community') }}" @if (request()->routeIs('school-archive.community')) aria-current="page" @endif>
                        <i class="fas fa-fw fa-building" aria-hidden="true"></i><span>{{ __('Consulta institucional') }}</span>
                    </a>
                </div>
            @endif

            <div class="sidebar-heading">{{ __('navigation.communication') }}</div>

            <div class="nav-item {{ request()->routeIs('support.user.*') ? 'active' : '' }}">
                <a class="nav-link" href="{{ route('support.user.index') }}" @if (request()->routeIs('support.user.*')) aria-current="page" @endif>
                    <i class="fas fa-fw fa-comments" aria-hidden="true"></i>
                    <span>{{ __('support.messages') }}</span>
                </a>
            </div>

            <div class="nav-item {{ request()->routeIs('announcements.received') ? 'active' : '' }}">
                <a class="nav-link" href="{{ route('announcements.received') }}">
                    <i class="fas fa-fw fa-bullhorn" aria-hidden="true"></i>
                    <span>{{ __($canManagePeople ? 'dashboard.received_announcements' : 'navigation.announcements') }}</span>
                </a>
            </div>
            @if ($canManagePeople)
                <div class="nav-item {{ request()->routeIs('announcements.*') && ! request()->routeIs('announcements.received') ? 'active' : '' }}">
                    <a class="nav-link" href="{{ route('announcements.index') }}">
                        <i class="fas fa-fw fa-edit" aria-hidden="true"></i>
                        <span>{{ __('dashboard.manage_announcements') }}</span>
                    </a>
                </div>
            @endif

            @if ($currentUser->isAdministrator())
                <div class="sidebar-heading">{{ __('navigation.administration') }}</div>

                <div class="nav-item {{ request()->routeIs('support.admin.*') ? 'active' : '' }}">
                    <a class="nav-link" href="{{ route('support.admin.index') }}" @if (request()->routeIs('support.admin.*')) aria-current="page" @endif>
                        <i class="fas fa-fw fa-headset" aria-hidden="true"></i>
                        <span>{{ __('support.center') }}</span>
                    </a>
                </div>
                <div class="nav-item {{ request()->routeIs('history-curriculum.*', 'knowledge-areas.*') ? 'active' : '' }}">
                    <a class="nav-link" href="{{ route('history-curriculum.index') }}">
                        <i class="fas fa-fw fa-layer-group" aria-hidden="true"></i>
                        <span>{{ __('navigation.areas_components') }}</span>
                    </a>
                </div>
                <div class="nav-item {{ request()->routeIs('audit-logs.*', 'operation-failures.index') ? 'active' : '' }}">
                    <a class="nav-link" href="{{ route('audit-logs.index') }}">
                        <i class="fas fa-fw fa-history" aria-hidden="true"></i>
                        <span>{{ __('navigation.audit') }}</span>
                    </a>
                </div>
            @endif

            <hr class="sidebar-divider d-none d-md-block">
            </div>
            </div>
        </nav>
        </div>

        <button class="sge-sidebar-backdrop d-lg-none" type="button" aria-label="{{ __('navigation.close_sidebar') }}" hidden></button>

        <div id="content-wrapper" class="d-flex flex-column">
            <div id="content">
                <main id="main-content" class="container-fluid" tabindex="-1">
                    @unless ($pageHeaderInContent ?? false)
                        <x-page-header>
                            <x-slot name="title">@yield('page-title', __('navigation.home'))</x-slot>
                            <x-slot name="actions">@yield('page-actions')</x-slot>
                        </x-page-header>
                    @endunless

                    @if (session('status'))
                        <div data-operation-failure-recorded="{{ session('_operation_failure_id') }}" class="alert alert-success" role="status" aria-live="polite">
                            {{ __(session('status')) }}
                        </div>
                    @endif
                    @if (session('error'))
                        <div data-operation-failure-recorded="{{ session('_operation_failure_id') }}" class="alert alert-danger" role="alert" tabindex="-1" data-operation-alert="{{ __('navigation.validation_failed') }}">
                            <p class="mb-0" data-operation-alert-content>{{ __(session('error')) }}</p>
                        </div>
                    @endif
                    @if (session('workspace_temporary_password'))
                        <div data-no-failure-monitor class="alert alert-warning" role="alert" aria-live="assertive">
                            <strong>{{ __('navigation.temporary_password') }}</strong>
                            <code class="ml-2">{{ session('workspace_temporary_password') }}</code>
                            <span class="d-block mt-1">{{ __('navigation.temporary_password_help') }}</span>
                        </div>
                    @endif

                    @if ($errors->any())
                        @php
                            $operationErrors = array_diff($errors->keys(), ['document', 'registry', 'registry_book_id', 'expected_version', 'history', 'period', 'academic_year', 'academic_period_id']) === [];
                        @endphp
                        <div data-operation-failure-recorded="{{ session('_operation_failure_id') }}" class="alert alert-danger sge-validation-summary" role="alert" tabindex="-1" data-validation-summary
                            @if($operationErrors) data-operation-alert="@yield('operation-alert-title', __('navigation.validation_failed'))" @endif>
                            <strong>{{ __('navigation.validation_failed') }}</strong>
                            @unless($operationErrors)<span>{{ __('navigation.check_fields') }}</span>@endunless
                            <ul class="mb-0 mt-2 pl-4" data-operation-alert-content>
                                @foreach ($errors->getMessages() as $field => $messages)
                                    @foreach ($messages as $error)
                                        <li><span data-validation-field="{{ $field }}">{{ __($error) }}</span></li>
                                    @endforeach
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @yield('content')
                </main>

                <nav class="navbar navbar-expand navbar-light bg-white topbar sge-bottom-bar" aria-label="{{ __('navigation.utility_bar') }}">
                    <ul class="navbar-nav mx-auto sge-topbar-controls">
                        <li class="nav-item d-lg-none">
                            <a class="nav-link sge-topbar-icon-button sge-topbar-home" href="{{ route('dashboard') }}"
                                aria-label="Beabá · {{ __('navigation.home') }}" @if (request()->routeIs('dashboard')) aria-current="page" @endif>
                                <img src="{{ asset('brand/logo.png') }}" width="24" height="32" alt="" decoding="async">
                            </a>
                        </li>
                        <li class="nav-item d-lg-none">
                            <button id="sidebarToggleControl" class="nav-link btn btn-link sge-topbar-icon-button sge-sidebar-toggle" type="button"
                                aria-controls="accordionSidebar" aria-expanded="false" aria-label="{{ __('navigation.open_sidebar') }}" title="{{ __('navigation.open_sidebar') }}">
                                <i class="fas fa-bars" aria-hidden="true"></i>
                            </button>
                        </li>
                        @php
                            $availableRoleViews = $currentUser->availableViews();
                            $currentRoleView = $currentUser->currentView();
                        @endphp
                        @if (count($availableRoleViews) > 1)
                            <li class="nav-item dropdown dropup no-arrow sge-theme-switcher">
                                <button class="nav-link btn btn-link dropdown-toggle sge-topbar-icon-button" type="button" id="roleViewDropdown"
                                    data-toggle="dropdown" aria-haspopup="true" aria-expanded="false"
                                    aria-label="{{ __('navigation.current_view', ['role' => __('roles.roles.'.$currentRoleView)]) }}"
                                    title="{{ __('navigation.current_view', ['role' => __('roles.roles.'.$currentRoleView)]) }}">
                                    <i class="fas fa-user-tag" aria-hidden="true"></i>
                                </button>
                                <div class="dropdown-menu dropdown-menu-right shadow" aria-labelledby="roleViewDropdown">
                                    <h2 class="dropdown-header">{{ __('navigation.system_view') }}</h2>
                                    @foreach ($availableRoleViews as $roleView)
                                        <form method="POST" action="{{ route('role-view.update') }}">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="role_view" value="{{ $roleView }}">
                                            <button type="submit" class="dropdown-item d-flex align-items-center justify-content-between"
                                                aria-pressed="{{ $currentRoleView === $roleView ? 'true' : 'false' }}">
                                                <span>{{ __('roles.roles.'.$roleView) }}</span>
                                                @if ($currentRoleView === $roleView)
                                                    <i class="fas fa-check ml-3" aria-hidden="true"></i>
                                                @endif
                                            </button>
                                        </form>
                                    @endforeach
                                </div>
                            </li>
                        @endif
                        <li class="nav-item dropdown dropup no-arrow sge-theme-switcher">
                            <button class="nav-link btn btn-link dropdown-toggle sge-topbar-icon-button" type="button" id="themeDropdown"
                                data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" aria-label="{{ __('theme.label') }}" title="{{ __('theme.label') }}">
                                <i class="fas fa-palette" aria-hidden="true"></i>
                            </button>
                            <div class="dropdown-menu dropdown-menu-right shadow" aria-labelledby="themeDropdown">
                                <h2 class="dropdown-header">{{ __('theme.label') }}</h2>
                                <p class="dropdown-header text-wrap mb-0">{{ __('theme.system_mode') }}</p>
                                @php
                                    $themeIcons = [
                                        'beaba' => 'fas fa-book-open',
                                        'govbr' => 'fas fa-landmark',
                                        'aurora-light' => 'fas fa-sun',
                                        'instagram-light' => 'fab fa-instagram',
                                        'tiktok-light' => 'fab fa-tiktok',
                                        'gmail-light' => 'fab fa-google',
                                        'outlook-light' => 'fas fa-envelope-open-text',
                                        'windows-light' => 'fab fa-microsoft',
                                        'ubuntu-light' => 'fab fa-ubuntu',
                                    ];
                                @endphp
                                @foreach (\App\Models\User::INTERFACE_THEMES as $theme => $themeLabel)
                                    <form method="POST" action="{{ route('theme.update') }}">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="theme" value="{{ $theme }}">
                                        <button type="submit" class="dropdown-item d-flex align-items-center justify-content-between"
                                            aria-pressed="{{ auth()->user()->interfaceTheme() === $theme ? 'true' : 'false' }}">
                                            <span class="sge-theme-option"><i class="sge-theme-icon {{ $themeIcons[$theme] ?? 'fas fa-palette' }}" data-theme-icon="{{ $theme }}" aria-hidden="true"></i>{{ __($themeLabel) }}</span>
                                            @if (auth()->user()->interfaceTheme() === $theme)
                                                <i class="fas fa-check ml-3" aria-hidden="true"></i>
                                            @endif
                                        </button>
                                    </form>
                                @endforeach
                            </div>
                        </li>
                        <li class="nav-item sge-language-switcher" aria-label="{{ __('navigation.language') }}">
                            @foreach ([
                                'pt_BR' => ['flag' => 'br.svg', 'label' => __('navigation.portuguese'), 'title' => __('navigation.change_to_portuguese')],
                                'it' => ['flag' => 'it.svg', 'label' => __('navigation.italian'), 'title' => __('navigation.change_to_italian')],
                            ] as $locale => $language)
                                <form method="POST" action="{{ route('locale.update') }}">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="locale" value="{{ $locale }}">
                                    <button type="submit" class="sge-language-button {{ app()->getLocale() === $locale ? 'is-active' : '' }}"
                                        lang="{{ $locale === 'pt_BR' ? 'pt-BR' : 'it' }}" title="{{ $language['title'] }}"
                                        aria-label="{{ $language['title'] }}" aria-pressed="{{ app()->getLocale() === $locale ? 'true' : 'false' }}">
                                        <img src="{{ asset('template/img/flags/'.$language['flag']) }}" width="28" height="20" alt="" aria-hidden="true">
                                        <span class="sr-only">{{ $language['label'] }}</span>
                                    </button>
                                </form>
                            @endforeach
                        </li>
                        <li class="nav-item">
                            <a class="nav-link sge-topbar-icon-button" href="#alertsCenter" id="alertsDropdown" role="button"
                                data-toggle="modal" aria-haspopup="dialog" aria-controls="alertsCenter" aria-label="{{ __('navigation.open_alerts') }}" title="{{ __('navigation.alerts') }}">
                                <i class="fas fa-bell fa-fw" aria-hidden="true"></i>
                                <span class="badge badge-danger badge-counter" data-alerts-badge @if ($topbarAlertCount === 0) hidden @endif>{{ $topbarAlertCount }}</span>
                            </a>
                        </li>

                        <li class="topbar-divider d-none d-sm-block" aria-hidden="true"></li>

                        <li class="nav-item dropdown dropup no-arrow">
                            <a class="nav-link dropdown-toggle" href="#" id="userDropdown" role="button"
                                data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" aria-label="{{ __('navigation.open_user_menu') }}" title="{{ __('navigation.user_menu') }}">
                                @if (auth()->user()->avatar)
                                    <img class="img-profile rounded-circle mr-2" src="{{ auth()->user()->avatar }}" alt="">
                                @else
                                    <span class="sge-user-initial mr-2">{{ mb_substr(auth()->user()->name, 0, 1) }}</span>
                                @endif
                                <span class="mr-2 d-none d-lg-inline text-gray-600 small text-right" title="{{ auth()->user()->name }} · {{ auth()->user()->activeRoleLabel() }}">
                                    <span class="d-block">{{ auth()->user()->name }}</span>
                                    <span class="d-block text-xs">{{ auth()->user()->activeRoleLabel(abbreviateSchool: true) }}</span>
                                </span>
                            </a>
                            <div class="dropdown-menu dropdown-menu-right shadow" aria-labelledby="userDropdown">
                                <a class="dropdown-item" href="{{ route('profile.edit') }}">
                                    <i class="fas fa-user fa-sm fa-fw mr-2 text-gray-500" aria-hidden="true"></i>
                                    {{ __('navigation.my_profile') }}
                                </a>
                                <div class="dropdown-divider"></div>
                                <form method="POST" action="{{ route('logout') }}">
                                    @csrf
                                    <button class="dropdown-item" type="submit">
                                        <i class="fas fa-sign-out-alt fa-sm fa-fw mr-2 text-gray-500" aria-hidden="true"></i>
                                        {{ __('navigation.logout') }}
                                    </button>
                                </form>
                            </div>
                        </li>
                    </ul>
                </nav>
            </div>
        </div>
    </div>

    @include('layouts.partials.alert-details')
    @include('layouts.partials.highlighted-announcements')
    @include('layouts.partials.confirm-action')
    @unless (request()->routeIs('support.*'))
        @include('support.chat', ['mode' => 'widget'])
    @endunless
    <dialog id="operation-alert-dialog" class="modal-content sge-operation-dialog" role="alertdialog" aria-modal="true" aria-labelledby="operation-alert-title" aria-describedby="operation-alert-description" data-no-failure-monitor>
        <div class="modal-header">
            <h2 id="operation-alert-title" class="modal-title h5"></h2>
        </div>
        <div id="operation-alert-description" class="modal-body"></div>
        <form method="dialog" class="modal-footer">
            <button type="submit" class="btn btn-primary" autofocus>{{ __('Fechar') }}</button>
        </form>
    </dialog>
    <livewire:diary-alert-manager />

    <script src="{{ asset('template/vendor/jquery/jquery.min.js') }}"></script>
    <script src="{{ asset('template/vendor/bootstrap/js/bootstrap.bundle.min.js') }}"></script>
    <script src="{{ asset('template/js/sge-confirm-modal.js') }}?v={{ filemtime(public_path('template/js/sge-confirm-modal.js')) }}"></script>
    <script src="{{ asset('template/js/sge-diary-alerts.js') }}?v={{ filemtime(public_path('template/js/sge-diary-alerts.js')) }}"></script>
    <script src="{{ asset('template/js/sge-diary-tabs.js') }}?v={{ filemtime(public_path('template/js/sge-diary-tabs.js')) }}"></script>
    <script src="{{ asset('template/vendor/jquery-easing/jquery.easing.min.js') }}"></script>
    <script src="{{ asset('template/js/sb-admin-2.min.js') }}"></script>
    <script src="{{ asset('template/js/sge-operation-failures.js') }}?v={{ filemtime(public_path('template/js/sge-operation-failures.js')) }}" data-report-url="{{ route('operation-failures.store') }}" data-app-url="{{ url('/') }}"></script>
    @include('layouts.partials.table-scripts')
    <script src="{{ asset('template/js/sge-table-drag.js') }}?v={{ filemtime(public_path('template/js/sge-table-drag.js')) }}"></script>
    <script src="{{ asset('template/js/sge-loading.js') }}?v={{ filemtime(public_path('template/js/sge-loading.js')) }}" data-loading-label="{{ __('Solicitação em processamento') }}"></script>
    <script src="{{ asset('template/js/sge-table-pagination.js') }}?v={{ filemtime(public_path('template/js/sge-table-pagination.js')) }}" data-previous="{{ __('Anterior') }}" data-next="{{ __('Próxima') }}" data-go-to-page="{{ __('Ir para página') }}" data-page="{{ __('Página :current de :total') }}" data-range="{{ __('Registros :first–:last de :total') }}" data-navigation="{{ __('Paginação da tabela') }}"></script>
    <script src="{{ asset('template/js/sge-navigation.js') }}?v={{ filemtime(public_path('template/js/sge-navigation.js')) }}" data-navigation-scope="{{ auth()->id() }}:{{ auth()->user()->currentView() }}" data-app-url="{{ url('/') }}"></script>
    <script src="{{ asset('template/js/sge-pdf-emission.js') }}?v={{ filemtime(public_path('template/js/sge-pdf-emission.js')) }}" data-app-url="{{ url('/') }}"></script>
    <script src="{{ asset('template/js/sge-support-chat.js') }}?v={{ filemtime(public_path('template/js/sge-support-chat.js')) }}"
        @can('manage-support') data-support-presence-url="{{ route('support.admin.presence') }}" @endcan defer></script>
    @livewireScripts(['url' => asset(config('app.debug') ? 'livewire/livewire.js' : 'livewire/livewire.min.js')])
    <script>
        const inputMasks = {
            cpf(value) {
                return value.replace(/\D/g, '').slice(0, 11)
                    .replace(/(\d{3})(\d)/, '$1.$2')
                    .replace(/(\d{3})(\d)/, '$1.$2')
                    .replace(/(\d{3})(\d{1,2})$/, '$1-$2');
            },
            cnpj(value) {
                return value.replace(/\D/g, '').slice(0, 14)
                    .replace(/(\d{2})(\d)/, '$1.$2')
                    .replace(/(\d{3})(\d)/, '$1.$2')
                    .replace(/(\d{3})(\d)/, '$1/$2')
                    .replace(/(\d{4})(\d{1,2})$/, '$1-$2');
            },
            cep(value) {
                return value.replace(/\D/g, '').slice(0, 8)
                    .replace(/(\d{5})(\d{1,3})$/, '$1-$2');
            },
            phone(value) {
                const digits = value.replace(/\D/g, '').slice(0, 11);

                if (digits.length <= 10) {
                    return digits
                        .replace(/(\d{2})(\d)/, '($1) $2')
                        .replace(/(\d{4})(\d)/, '$1-$2');
                }

                return digits
                    .replace(/(\d{2})(\d)/, '($1) $2')
                    .replace(/(\d{5})(\d)/, '$1-$2');
            },
            email(value) {
                return value.replace(/\s+/g, '').toLowerCase();
            },
            digits(value, input) {
                const limit = Number(input.dataset.maskMax || input.maxLength || 0);
                const digits = value.replace(/\D/g, '');

                return limit > 0 ? digits.slice(0, limit) : digits;
            },
            year(value) {
                return value.replace(/\D/g, '').slice(0, 4);
            },
            decimal(value) {
                const normalized = value.replace(/[^\d,.]/g, '').replace(/\./g, ',');
                const parts = normalized.split(',');

                if (parts.length === 1) {
                    return parts[0];
                }

                return `${parts.shift()},${parts.join('').slice(0, 2)}`;
            },
            percentage(value) {
                const digits = value.replace(/\D/g, '').slice(0, 3);
                const number = Math.min(Number(digits || 0), 100);

                return digits === '' ? '' : String(number);
            },
        };

        const applyInputMask = (input) => {
            const maskName = input.dataset.mask || (input.type === 'email' ? 'email' : null);
            const mask = maskName ? inputMasks[maskName] : null;

            if (!mask) {
                return;
            }

            const cursorAtEnd = input.selectionStart === input.value.length;
            input.value = mask(input.value, input);

            if (cursorAtEnd && typeof input.setSelectionRange === 'function') {
                try {
                    input.setSelectionRange(input.value.length, input.value.length);
                } catch (error) {
                }
            }
        };

        document.querySelectorAll('[data-mask], input[type="email"]').forEach(applyInputMask);

        document.addEventListener('input', (event) => {
            if (event.target instanceof HTMLInputElement && (event.target.dataset.mask || event.target.type === 'email')) {
                applyInputMask(event.target);
            }
        });

        let generatedFieldId = 0;
        const connectFormLabels = (scope = document) => {
            const groups = [];

            if (scope instanceof Element && scope.matches('.form-group')) {
                groups.push(scope);
            }

            scope.querySelectorAll?.('.form-group').forEach((group) => groups.push(group));

            groups.forEach((group) => {
                const controls = Array.from(group.querySelectorAll('input:not([type="hidden"]), select, textarea'))
                    .filter((control) => control.closest('.form-group') === group);
                const label = group.querySelector('label');

                if (controls.length !== 1 || !label || label.contains(controls[0])) {
                    return;
                }

                const control = controls[0];
                const currentIdIsUnique = control.id && document.getElementById(control.id) === control;

                if (!currentIdIsUnique) {
                    generatedFieldId += 1;
                    control.id = `sge-field-${generatedFieldId}`;
                    control.dataset.sgeGeneratedId = 'true';
                }

                label.htmlFor = control.id;
            });
        };

        connectFormLabels();

        const formLabelObserver = new MutationObserver((mutations) => {
            mutations.forEach((mutation) => {
                mutation.addedNodes.forEach((node) => {
                    if (node instanceof Element) {
                        connectFormLabels(node);
                    }
                });
            });
        });

        formLabelObserver.observe(document.getElementById('main-content'), {
            childList: true,
            subtree: true,
        });

        const syncExportLink = (link) => {
            link.href = `${link.dataset.baseHref}${window.location.search}`;
        };

        document.querySelectorAll('.js-current-query-export').forEach((link) => {
            syncExportLink(link);
            ['click', 'mousedown', 'focus', 'mouseenter'].forEach((eventName) => {
                link.addEventListener(eventName, () => syncExportLink(link));
            });
        });

        document.querySelectorAll('[data-role-select]').forEach((roleSelect) => {
            const form = roleSelect.closest('form');
            const positionSelect = form?.querySelector('[data-manager-position]');

            if (!positionSelect) {
                return;
            }

            const syncPosition = () => {
                const isManager = roleSelect.value === @json(\App\Models\PersonSchoolRole::ROLE_MANAGER);

                positionSelect.disabled = !isManager;
                positionSelect.required = isManager;

                if (!isManager) {
                    positionSelect.value = '';
                }
            };

            roleSelect.addEventListener('change', syncPosition);
            syncPosition();
        });

        const formLoading = new Map();
        const preservedSubmitValues = new WeakMap();
        const resetSubmitLoading = (targetForm = null) => {
            if (targetForm) {
                formLoading.get(targetForm)?.();
                formLoading.delete(targetForm);
            } else {
                formLoading.forEach((finish) => finish());
                formLoading.clear();
            }

            const forms = targetForm ? [targetForm] : document.querySelectorAll('form[data-processing="true"]');

            forms.forEach((form) => {
                preservedSubmitValues.get(form)?.remove();
                preservedSubmitValues.delete(form);
                form.dataset.processing = 'false';
                form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach((button) => {
                    button.disabled = false;
                    button.classList.remove('is-processing');
                    button.removeAttribute('aria-busy');

                    if (!button.dataset.originalHtml) {
                        return;
                    }

                    if (button.tagName === 'BUTTON') {
                        button.innerHTML = button.dataset.originalHtml;
                    } else {
                        button.value = button.dataset.originalHtml;
                    }
                });
            });
        };

        const showSubmitLoading = (form, submitter) => {
            if (form.dataset.noLoading === 'true' || form.dataset.processing === 'true') {
                return;
            }

            form.dataset.processing = 'true';

            const button = submitter?.matches?.('button, input[type="submit"]')
                ? submitter
                : form.querySelector('button[type="submit"], input[type="submit"]');

            if (button) {
                if (button.name) {
                    const submittedValue = document.createElement('input');
                    submittedValue.type = 'hidden';
                    submittedValue.name = button.name;
                    submittedValue.value = button.value;
                    form.appendChild(submittedValue);
                    preservedSubmitValues.set(form, submittedValue);
                }
                button.dataset.originalHtml = button.tagName === 'BUTTON' ? button.innerHTML : button.value;
                button.classList.add('is-processing');
                button.setAttribute('aria-busy', 'true');
                button.disabled = true;

                const loadingLabel = button.dataset.loadingLabel || @js(__('Processando...'));

                if (button.tagName === 'BUTTON') {
                    button.innerHTML = `<span class="sge-button-spinner" aria-hidden="true"></span>${loadingLabel}`;
                } else {
                    button.value = loadingLabel;
                }
            }

            form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach((otherButton) => {
                if (otherButton !== button) {
                    otherButton.disabled = true;
                }
            });

            formLoading.set(form, window.sgeLoading.start());

            if (form.dataset.downloadForm === 'true') {
                window.setTimeout(() => resetSubmitLoading(form), 4500);
            }
        };

        const isLivewireForm = (form) => Array.from(form.attributes)
            .some((attribute) => attribute.name.startsWith('wire:submit'));

        document.querySelectorAll('form').forEach((form) => {
            form.addEventListener('submit', (event) => {
                if (event.defaultPrevented || isLivewireForm(form)) {
                    return;
                }

                showSubmitLoading(form, event.submitter);
            });
        });

        document.querySelectorAll('.nav-item.active > .nav-link, .collapse-item.active').forEach((link) => {
            link.setAttribute('aria-current', 'page');
        });

        const bottomBar = document.querySelector('#content > .sge-bottom-bar');
        const mainContent = document.getElementById('main-content');
        if (bottomBar && mainContent) {
            const syncBottomBarClearance = () => {
                document.documentElement.style.setProperty('--sge-bottom-bar-clearance', `${bottomBar.offsetHeight + 8}px`);
            };
            syncBottomBarClearance();
            new ResizeObserver(syncBottomBarClearance).observe(bottomBar);

            mainContent.addEventListener('focusin', ({ target }) => {
                requestAnimationFrame(() => {
                    if (target === mainContent || target !== document.activeElement || target.closest('.modal')) return;
                    const bounds = target.getBoundingClientRect();
                    const bar = bottomBar.getBoundingClientRect();
                    if (bounds.bottom > bar.top && bounds.top < bar.bottom) {
                        target.scrollIntoView({ block: 'end', inline: 'nearest', behavior: 'instant' });
                    }
                });
            });
        }

        let nextTableHintId = 0;
        const syncResponsiveTableHints = () => {
            document.querySelectorAll('.table-responsive').forEach((container) => {
                const visible = container.offsetParent !== null && container.getBoundingClientRect().height > 0;
                const needsHorizontalScroll = visible && container.scrollWidth > container.clientWidth + 2;
                const currentHint = container.previousElementSibling?.matches('[data-table-scroll-hint]')
                    ? container.previousElementSibling
                    : null;

                container.classList.toggle('sge-has-horizontal-scroll', needsHorizontalScroll);

                if (needsHorizontalScroll && !container.hasAttribute('tabindex')) {
                    container.tabIndex = 0;
                    container.dataset.sgeScrollFocus = '';
                } else if (!needsHorizontalScroll && container.hasAttribute('data-sge-scroll-focus')) {
                    container.removeAttribute('tabindex');
                    delete container.dataset.sgeScrollFocus;
                }

                if (needsHorizontalScroll && !currentHint) {
                    const hint = document.createElement('p');
                    hint.className = 'sge-table-scroll-hint';
                    hint.dataset.tableScrollHint = '';
                    hint.innerHTML = '<i class="fas fa-arrows-alt-h" aria-hidden="true"></i><span></span>';
                    hint.querySelector('span').textContent = @js(__('Deslize, arraste com o mouse ou use as setas para ver todas as colunas.'));
                    container.before(hint);
                } else if (!needsHorizontalScroll && currentHint) {
                    currentHint.remove();
                }

                if (needsHorizontalScroll) {
                    const hint = container.previousElementSibling;
                    const hintId = container.dataset.sgeScrollHintId ?? `sge-table-scroll-hint-${++nextTableHintId}`;
                    container.dataset.sgeScrollHintId = hintId;
                    hint.id = hintId;
                    const descriptions = (container.getAttribute('aria-describedby') ?? '').split(/\s+/).filter(Boolean);
                    if (!descriptions.includes(hintId)) {
                        container.setAttribute('aria-describedby', [...descriptions, hintId].join(' '));
                    }
                } else if (container.dataset.sgeScrollHintId) {
                    const descriptions = (container.getAttribute('aria-describedby') ?? '').split(/\s+/)
                        .filter(id => id && id !== container.dataset.sgeScrollHintId);
                    if (descriptions.length) container.setAttribute('aria-describedby', descriptions.join(' '));
                    else container.removeAttribute('aria-describedby');
                }
            });
        };

        let tableHintFrame = null;
        const scheduleResponsiveTableHints = () => {
            if (tableHintFrame !== null) {
                window.cancelAnimationFrame(tableHintFrame);
            }

            tableHintFrame = window.requestAnimationFrame(() => {
                tableHintFrame = null;
                syncResponsiveTableHints();
            });
        };

        window.addEventListener('resize', scheduleResponsiveTableHints);
        new MutationObserver(scheduleResponsiveTableHints).observe(document.getElementById('content') ?? document.body, {
            childList: true,
            subtree: true,
        });
        scheduleResponsiveTableHints();

        const isPdfReportLink = (link) => {
            try {
                const url = new URL(link.href, window.location.href);

                return /(?:\/pdf|-pdf)\/?$/i.test(url.pathname);
            } catch (error) {
                return false;
            }
        };

        const openPdfReportsInNewTab = (root = document) => {
            root.querySelectorAll?.('a[href]').forEach((link) => {
                if (!isPdfReportLink(link)) {
                    return;
                }

                link.target = '_blank';
                link.rel = 'noopener';
            });
        };

        openPdfReportsInNewTab();
        document.addEventListener('click', (event) => {
            const link = event.target.closest?.('a[href]');

            if (link && isPdfReportLink(link)) {
                link.target = '_blank';
                link.rel = 'noopener';
            }
        }, true);

        const validationSummary = document.querySelector('[data-validation-summary]');

        if (validationSummary && !validationSummary.hasAttribute('data-operation-alert')) {
            validationSummary.focus();
        }

        const revealActiveSectionTab = (tabList) => {
            const active = tabList.querySelector('[data-academic-tab].is-active');
            if (!active || !tabList.clientWidth) return;
            const bounds = tabList.getBoundingClientRect();
            const selected = active.getBoundingClientRect();
            // Alinhe o início do card para respeitar o snap horizontal da faixa.
            if (selected.left < bounds.left + 8 || selected.right > bounds.right - 8) {
                tabList.scrollLeft += selected.left - bounds.left - 8;
            }
        };

        const initializeSectionTabs = (root = document) => {
            root.querySelectorAll?.('[data-section-tabs]').forEach((tabList) => {
                if (tabList.dataset.sectionTabsReady === '1') {
                    return;
                }

                tabList.dataset.sectionTabsReady = '1';
                const tabs = [...tabList.querySelectorAll('[data-academic-tab]')];
                const container = tabList.parentElement;
                const scrollHint = document.createElement('div');
                scrollHint.className = 'sge-tabs-scroll-hint';
                scrollHint.setAttribute('role', 'status');
                scrollHint.innerHTML = '<span>{{ __('Deslize as guias para ver mais opções') }}</span><i class="fas fa-arrow-right" aria-hidden="true"></i>';
                tabList.before(scrollHint);
                const updateScrollHint = () => {
                    const overflows = tabList.scrollWidth > tabList.clientWidth + 2;
                    const atEnd = tabList.scrollLeft + tabList.clientWidth >= tabList.scrollWidth - 4;
                    scrollHint.hidden = !overflows || atEnd;
                };
                tabList.addEventListener('scroll', updateScrollHint, { passive: true });
                window.addEventListener('resize', () => {
                    revealActiveSectionTab(tabList);
                    updateScrollHint();
                });
                requestAnimationFrame(updateScrollHint);
                const names = tabs.map((tab) => tab.dataset.academicTab);
                const defaultName = names.includes(tabList.dataset.defaultTab) ? tabList.dataset.defaultTab : names[0];
                const sectionForTarget = (target) => {
                    for (let panel = target?.closest('[data-academic-panel]'); panel; panel = panel.parentElement?.closest('[data-academic-panel]')) {
                        if (names.includes(panel.dataset.academicPanel)) return panel.dataset.academicPanel;
                    }
                };
                const nameFromHash = (preferValidation = false) => {
                    if (preferValidation && document.querySelector('[data-validation-summary]')) return defaultName;
                    const hash = window.location.hash.replace('#section-', '');
                    if (names.includes(hash)) return hash;
                    // Links para um campo também precisam abrir o painel que o contém.
                    try {
                        const target = document.getElementById(decodeURIComponent(location.hash.slice(1)));
                        const section = sectionForTarget(target);
                        if (section) return section;
                    } catch (_) {}
                    const saved = window.sgeNavigation?.section();
                    return names.includes(saved) ? saved : sectionForTarget(document.getElementById('section-' + saved)) || defaultName;
                };

                const activate = (name, updateHash = false) => {
                    const panels = [...container.querySelectorAll('[data-academic-panel]')]
                        .filter((panel) => names.includes(panel.dataset.academicPanel));
                    const selected = names.includes(name) ? name : defaultName;

                    tabs.forEach((tab) => {
                        const active = tab.dataset.academicTab === selected;
                        const panel = panels.find((item) => item.dataset.academicPanel === tab.dataset.academicTab);
                        const tabId = tab.id || 'section-tab-' + tab.dataset.academicTab;
                        tab.id = tabId;
                        tab.setAttribute('aria-controls', panel?.id || 'section-' + tab.dataset.academicTab);
                        tab.classList.toggle('is-active', active);
                        tab.setAttribute('aria-selected', active ? 'true' : 'false');
                        tab.setAttribute('tabindex', active ? '0' : '-1');
                    });
                    panels.forEach((panel) => {
                        panel.id = panel.id || 'section-' + panel.dataset.academicPanel;
                        panel.hidden = panel.dataset.academicPanel !== selected;
                        const ownerTab = tabs.find((tab) => tab.dataset.academicTab === panel.dataset.academicPanel);
                        if (ownerTab) {
                            panel.setAttribute('aria-labelledby', ownerTab.id);
                        }
                        panel.setAttribute('tabindex', '0');
                    });

                    if (updateHash) {
                        history.replaceState(history.state, '', '#section-' + selected);
                    }
                    if (!tabList.closest('[data-academic-panel][hidden]')) {
                        window.sgeNavigation?.rememberSection(selected);
                    }
                    requestAnimationFrame(() => {
                        container.querySelectorAll('[data-section-tabs]').forEach(revealActiveSectionTab);
                        updateScrollHint();
                    });
                };

                tabs.forEach((tab) => tab.addEventListener('click', (event) => {
                    event.preventDefault();
                    activate(tab.dataset.academicTab, true);
                }));
                tabs.forEach((tab, index) => tab.addEventListener('keydown', (event) => {
                    const keys = ['ArrowLeft', 'ArrowRight', 'Home', 'End'];
                    if (! keys.includes(event.key)) {
                        return;
                    }

                    event.preventDefault();
                    const nextIndex = event.key === 'Home'
                        ? 0
                        : event.key === 'End'
                            ? tabs.length - 1
                            : (index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
                    tabs[nextIndex].focus();
                    activate(tabs[nextIndex].dataset.academicTab, true);
                }));
                tabs.forEach((tab) => tab.querySelectorAll('i').forEach((icon) => icon.setAttribute('aria-hidden', 'true')));
                window.addEventListener('hashchange', () => activate(nameFromHash()));
                activate(nameFromHash(true));
            });
        };

        initializeSectionTabs();

        document.addEventListener('livewire:init', () => {
            Livewire.hook('morphed', () => {
                initializeSectionTabs();
                window.dispatchEvent(new Event('hashchange'));
            });
        });

        window.addEventListener('pageshow', () => resetSubmitLoading());
    </script>
    <script src="{{ asset('template/js/sge-form-accessibility.js') }}?v={{ filemtime(public_path('template/js/sge-form-accessibility.js')) }}"></script>
    <script src="{{ asset('template/js/sge-operation-alert.js') }}?v={{ filemtime(public_path('template/js/sge-operation-alert.js')) }}"></script>
    @stack('scripts')
</body>

</html>
