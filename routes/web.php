<?php

use App\Http\Controllers\AcademicCalendarPdfController;
use App\Http\Controllers\AcademicCourseController;
use App\Http\Controllers\AcademicMatricesPdfController;
use App\Http\Controllers\AcademicPeriodController;
use App\Http\Controllers\AcademicYearAttendanceReportPdfController;
use App\Http\Controllers\AcademicYearClosureController;
use App\Http\Controllers\AcademicYearController;
use App\Http\Controllers\AcademicYearFinalResultsPdfController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\AttendanceJustificationController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\CalendarDayController;
use App\Http\Controllers\ClassAcademicDocumentsController;
use App\Http\Controllers\CompletionAttestationController;
use App\Http\Controllers\ClassFinalResultsPdfController;
use App\Http\Controllers\CredentialArchiveController;
use App\Http\Controllers\CredentialRegistryController;
use App\Http\Controllers\CurriculumComponentController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DataQualityController;
use App\Http\Controllers\DocumentIssuanceController;
use App\Http\Controllers\DocumentSignatureController;
use App\Http\Controllers\EnrollmentPdfController;
use App\Http\Controllers\FreeCourseCertificateController;
use App\Http\Controllers\FreeCourseController;
use App\Http\Controllers\GoogleWorkspaceController;
use App\Http\Controllers\HistoryCurriculumCatalogController;
use App\Http\Controllers\InstitutionalSchoolRecordController;
use App\Http\Controllers\KnowledgeAreaController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\ManagementSubstitutionController;
use App\Http\Controllers\OfficialDocumentController;
use App\Http\Controllers\PersonContactController;
use App\Http\Controllers\PersonController;
use App\Http\Controllers\PersonRoleController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RecordPdfController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RoleViewController;
use App\Http\Controllers\SchoolAcademicYearController;
use App\Http\Controllers\SchoolClassComponentController;
use App\Http\Controllers\SchoolClassController;
use App\Http\Controllers\SchoolClassScheduleController;
use App\Http\Controllers\SchoolClassSchedulePdfController;
use App\Http\Controllers\SchoolConceptController;
use App\Http\Controllers\SchoolArchiveController;
use App\Http\Controllers\SchoolController;
use App\Http\Controllers\SchoolRecordEvidenceController;
use App\Http\Controllers\StudentAcademicHistoryController;
use App\Http\Controllers\StudentDiaryController;
use App\Http\Controllers\StudentEnrollmentCertificateController;
use App\Http\Controllers\StudentEnrollmentController;
use App\Http\Controllers\StudentMapController;
use App\Http\Controllers\StudentPeriodConvalidationController;
use App\Http\Controllers\StudentReportCardController;
use App\Http\Controllers\StudentSocioeconomicController;
use App\Http\Controllers\SupportChatController;
use App\Http\Controllers\TeacherDiaryController;
use App\Http\Controllers\TeacherScheduleController;
use App\Http\Controllers\TechnicalClassController;
use App\Http\Controllers\TechnicalCredentialController;
use App\Http\Controllers\TechnicalProgramController;
use App\Http\Controllers\TechnicalProgramMatrixController;
use App\Http\Controllers\ThemeController;
use App\Http\Controllers\UserOperationFailureController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    if (auth()->check()) {
        return redirect()->route('dashboard');
    }

    return view('welcome');
})->name('login');

Route::get('/auth/google', [GoogleController::class, 'redirect'])->name('auth.google.redirect');
Route::get('/auth/google/callback', [GoogleController::class, 'callback'])->name('auth.google.callback');
Route::get('/documentos/verificar', [ReportController::class, 'verifyForm'])->name('documents.verify.form');
Route::post('/documentos/verificar', [ReportController::class, 'lookup'])->name('documents.verify.lookup');
Route::get('/documentos/verificar/{code}', [ReportController::class, 'verify'])->name('documents.verify');
Route::view('/documentos/emissao-urgente', 'reports.credential-priority')->name('documents.credential-priority');

Route::get('/dashboard', DashboardController::class)->middleware(['auth', 'profile.complete'])->name('dashboard');
Route::get('/calendario-escolar', [DashboardController::class, 'calendar'])->middleware(['auth', 'profile.complete'])->name('dashboard.calendar');
Route::get('/indicadores', [DashboardController::class, 'indicators'])->middleware(['auth', 'profile.complete'])->name('dashboard.indicators');

Route::get('/meu-cadastro', [ProfileController::class, 'edit'])->middleware('auth')->name('profile.edit');
Route::put('/meu-cadastro', [ProfileController::class, 'update'])->middleware('auth')->name('profile.update');
Route::patch('/tema', [ThemeController::class, 'update'])->middleware('auth')->name('theme.update');
Route::patch('/visao', [RoleViewController::class, 'update'])->middleware('auth')->name('role-view.update');
Route::patch('/idioma', [LocaleController::class, 'update'])->middleware('auth')->name('locale.update');

Route::post('recados/{announcement}/visto', [AnnouncementController::class, 'seen'])->middleware('auth')->name('announcements.seen');
Route::get('recados/recebidos', [AnnouncementController::class, 'received'])->middleware('auth')->name('announcements.received');

Route::post('operacoes/falhas', [UserOperationFailureController::class, 'store'])->middleware(['auth', 'throttle:60,1'])->name('operation-failures.store');

Route::middleware('auth')->controller(SupportChatController::class)->group(function (): void {
    $conversationRoutes = function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/dados', 'state')->name('state');
        Route::get('/conversas/{conversation}/historico', 'history')->whereNumber('conversation')->name('history');
        Route::get('/anexos/{attachment}', 'attachment')->whereNumber('attachment')->name('attachment');
        Route::post('/conversas/{conversation}/mensagens', 'reply')->whereNumber('conversation')
            ->middleware('throttle:30,1,support-messages')->name('reply');
        Route::post('/confirmacoes', 'receipts')->name('receipts');
    };

    Route::prefix('mensagens')->name('support.user.')->group(function () use ($conversationRoutes): void {
        $conversationRoutes();
        Route::get('/notificacoes', 'notifications')->name('notifications');
        Route::post('/conversas', 'store')->middleware('throttle:30,1,support-messages')->name('store');
    });

    Route::prefix('central-de-atendimento')->name('support.admin.')->middleware('can:manage-support')
        ->group(function () use ($conversationRoutes): void {
            $conversationRoutes();
            Route::post('/presenca', 'presence')->name('presence');
            Route::patch('/conversas/{conversation}/situacao', 'status')->whereNumber('conversation')->name('status');
        });
});

Route::middleware(['auth', 'profile.complete'])->group(function (): void {
    Route::resource('escolas', SchoolController::class)
        ->parameters(['escolas' => 'school'])
        ->names('schools')
        ->except(['show']);
    Route::get('escolas/{school}/pdf', [RecordPdfController::class, 'school'])->name('schools.pdf');
    Route::get('escolas/{school}/atos-autorizativos', [SchoolController::class, 'editAuthorizations'])->name('schools.document-authorizations.edit');
    Route::put('escolas/{school}/atos-autorizativos', [SchoolController::class, 'updateAuthorizations'])->name('schools.document-authorizations.update');
    Route::get('escolas/{school}/conceitos', [SchoolConceptController::class, 'index'])->name('schools.concepts.index');
    Route::put('escolas/{school}/criterios-academicos', [SchoolConceptController::class, 'updateCriteria'])->name('schools.academic-criteria.update');
    Route::post('escolas/{school}/conceitos/padrao', [SchoolConceptController::class, 'storeDefault'])->name('schools.concepts.default');
    Route::post('escolas/{school}/conceitos', [SchoolConceptController::class, 'store'])->name('schools.concepts.store');
    Route::put('escolas/{school}/conceitos/{concept}', [SchoolConceptController::class, 'update'])->name('schools.concepts.update');
    Route::delete('escolas/{school}/conceitos/{concept}', [SchoolConceptController::class, 'destroy'])->name('schools.concepts.destroy');
    Route::get('escolas/{school}/anos-letivos', [SchoolAcademicYearController::class, 'index'])->name('schools.academic-years.index');
    Route::get('escolas/{school}/anos-letivos/create', [AcademicYearController::class, 'create'])->name('schools.academic-years.create');
    Route::post('escolas/{school}/anos-letivos', [AcademicYearController::class, 'store'])->name('schools.academic-years.store');

    Route::resource('pessoas', PersonController::class)
        ->parameters(['pessoas' => 'person'])
        ->names('people');
    Route::get('pessoas/{person}/recibo-voluntario', [RecordPdfController::class, 'volunteerReceipt'])->name('people.volunteer-receipt');
    Route::get('pessoas/{person}/atestado-de-conclusao', [CompletionAttestationController::class, 'create'])->name('people.completion-attestation.create');
    Route::post('pessoas/{person}/atestado-de-conclusao', [CompletionAttestationController::class, 'store'])->name('people.completion-attestation.store');
    Route::get('pessoas/{person}/pdf', [RecordPdfController::class, 'person'])->name('people.pdf');
    Route::post('pessoas/{person}/google-workspace', [GoogleWorkspaceController::class, 'store'])->name('people.google-workspace.store');
    Route::get('pessoas/{person}/vida-escolar', [StudentMapController::class, 'show'])->name('people.student-map.show');
    Route::get('historicos-escolares', [StudentAcademicHistoryController::class, 'index'])->name('student-histories.index');
    Route::get('historicos-escolares/sessao', [StudentAcademicHistoryController::class, 'editorSession'])->name('student-histories.editor-session');
    Route::get('historicos-escolares/{person}', [StudentAcademicHistoryController::class, 'student'])->name('student-histories.student');
    Route::post('pessoas/{person}/historicos/{history}/identificar-curso', [StudentAcademicHistoryController::class, 'identifyTechnicalCourse'])->name('people.histories.identify-course');
    Route::post('historicos-escolares/{person}/{stage}', [StudentAcademicHistoryController::class, 'unified'])->name('student-histories.unified');
    Route::post('historicos-escolares/{person}/{stage}/aproveitar/{year}', [StudentAcademicHistoryController::class, 'importYear'])->name('student-histories.import-year');
    Route::get('pessoas/{person}/mapa-do-estudante', fn ($person) => redirect()->route('people.student-map.show', $person));
    Route::get('pessoas/{person}/historicos/create', [StudentAcademicHistoryController::class, 'create'])->name('people.histories.create');
    Route::match(['PUT', 'DELETE'], 'pessoas/{person}/historicos/rascunho', [StudentAcademicHistoryController::class, 'updateEditorDraft'])->name('people.histories.create-draft');
    Route::match(['PUT', 'DELETE'], 'pessoas/{person}/historicos/{history}/rascunho', [StudentAcademicHistoryController::class, 'updateEditorDraft'])->name('people.histories.edit-draft');
    Route::post('pessoas/{person}/historicos', [StudentAcademicHistoryController::class, 'store'])->name('people.histories.store');
    Route::get('pessoas/{person}/historicos/{history}', [StudentAcademicHistoryController::class, 'show'])->name('people.histories.show');
    Route::get('pessoas/{person}/historicos/{history}/edit', [StudentAcademicHistoryController::class, 'edit'])->name('people.histories.edit');
    Route::get('pessoas/{person}/historicos/{history}/dados', [StudentAcademicHistoryController::class, 'editDetails'])->name('people.histories.details.edit');
    Route::put('pessoas/{person}/historicos/{history}/dados', [StudentAcademicHistoryController::class, 'updateDetails'])->name('people.histories.details.update');
    Route::put('pessoas/{person}/historicos/{history}', [StudentAcademicHistoryController::class, 'update'])->name('people.histories.update');
    Route::delete('pessoas/{person}/historicos/{history}', [StudentAcademicHistoryController::class, 'destroy'])->name('people.histories.destroy');
    Route::delete('pessoas/{person}/historicos/{history}/anos/{year}', [StudentAcademicHistoryController::class, 'destroyYear'])->name('people.histories.years.destroy');
    Route::get('pessoas/{person}/historicos/{history}/preparar-oficial', [StudentAcademicHistoryController::class, 'prepareOfficial'])->name('people.histories.prepare-official');
    Route::post('pessoas/{person}/historicos/{history}/registrar-oficial', [StudentAcademicHistoryController::class, 'pdf'])->name('people.histories.register-official');
    Route::get('pessoas/{person}/historicos/{history}/pdf', [StudentAcademicHistoryController::class, 'pdf'])->name('people.histories.pdf');
    Route::post('pessoas/{person}/contatos', [PersonContactController::class, 'store'])->name('people.contacts.store');
    Route::put('pessoas/{person}/contatos/{contact}', [PersonContactController::class, 'update'])->name('people.contacts.update');
    Route::delete('pessoas/{person}/contatos/{contact}', [PersonContactController::class, 'destroy'])->name('people.contacts.destroy');

    Route::post('pessoas/{person}/vinculos', [PersonRoleController::class, 'store'])->name('people.roles.store');
    Route::patch('pessoas/{person}/vinculos/{role}/ativar', [PersonRoleController::class, 'activate'])->name('people.roles.activate');
    Route::patch('pessoas/{person}/vinculos/{role}/desativar', [PersonRoleController::class, 'deactivate'])->name('people.roles.deactivate');
    Route::put('pessoas/{person}/vinculos/{role}', [PersonRoleController::class, 'update'])->name('people.roles.update');
    Route::delete('pessoas/{person}/vinculos/{role}', [PersonRoleController::class, 'destroy'])->name('people.roles.destroy');

    Route::redirect('pendencias', 'conformidade');
    Route::get('conformidade', [DataQualityController::class, 'index'])->name('data-quality.index');
    Route::get('conformidade/pdf', [DataQualityController::class, 'pdf'])->name('data-quality.pdf');

    Route::get('documentos-oficiais', [OfficialDocumentController::class, 'create'])->name('official-documents.create');
    Route::get('documentos-oficiais/{document}/reeditar', [OfficialDocumentController::class, 'create'])->name('official-documents.edit');
    Route::get('documentos-oficiais/{document}/reemitir', [OfficialDocumentController::class, 'reissue'])->name('official-documents.reissue');
    Route::get('documentos-oficiais/{document}/privatizar', [OfficialDocumentController::class, 'choosePrivateOwner'])->name('official-documents.private-owner');
    Route::patch('documentos-oficiais/{document}/visibilidade', [OfficialDocumentController::class, 'updateVisibility'])->name('official-documents.visibility');
    Route::delete('documentos-oficiais/{document}', [OfficialDocumentController::class, 'destroy'])->name('official-documents.destroy');
    Route::post('documentos-oficiais/pdf', [OfficialDocumentController::class, 'store'])->name('official-documents.store');
    Route::get('matriculas/{enrollment}/ficha-socioeconomica/pdf', [StudentSocioeconomicController::class, 'pdf'])->name('enrollments.socioeconomic.pdf');
    Route::patch('matriculas/{enrollment}/oferta-tecnica', [StudentEnrollmentController::class, 'technicalOffer'])->name('enrollments.technical-offer');
    Route::post('anos-letivos/{academicYear}/cursos/{course}/componentes-do-curso-tecnico', [TechnicalProgramMatrixController::class, 'store'])->name('academic-years.courses.technical-components');
    Route::get('assinaturas', [DocumentSignatureController::class, 'index'])->name('document-signatures.index');
    Route::get('assinaturas/documentos/{document}', [DocumentSignatureController::class, 'show'])->name('document-signatures.show');
    Route::get('assinaturas/documentos/{document}/original', [DocumentSignatureController::class, 'original'])->name('document-signatures.original');
    Route::post('assinaturas/documentos/{document}', [DocumentSignatureController::class, 'upload'])->name('document-signatures.upload');
    Route::get('assinaturas/versoes/{version}/{file}', [DocumentSignatureController::class, 'download'])->name('document-signatures.download');
    Route::prefix('secretaria-escolar')->name('school-archive.')->controller(SchoolArchiveController::class)->group(function (): void {
        Route::get('/', 'schools')->name('schools');
        Route::get('comunidade', 'community')->name('community');
        Route::get('arquivo/{document}', 'document')->name('document');
        Route::post('arquivo/{document}/versoes', 'version')->name('version');
        Route::patch('arquivo/{document}/conferencia', 'review')->name('review');
        Route::patch('arquivo/{document}/temporalidade', 'retention')->name('retention');
        Route::patch('arquivo/{document}/retirar', 'withdraw')->name('withdraw');
        Route::get('arquivo/{document}/versoes/{version}', 'download')->whereNumber('version')->name('download');
        Route::get('escola/{school}', 'show')->name('show');
        Route::get('escola/{school}/arquivo', 'documents')->name('documents');
        Route::get('escola/{school}/auditoria', 'audit')->name('audit');
        Route::get('escola/{school}/diarios', 'diaries')->name('diaries');
        Route::get('escola/{school}/pastas/{group}', 'folders')->whereIn('group', ['student', 'staff'])->name('folders');
        Route::get('escola/{school}/pastas/{group}/{person}', 'folder')->whereIn('group', ['student', 'staff'])->name('folder');
        Route::put('escola/{school}/pastas/{group}/{person}/checklist', 'checklist')->whereIn('group', ['student', 'staff'])->name('checklist');
        Route::get('escola/{school}/novo', 'create')->name('create');
        Route::post('escola/{school}/arquivo', 'store')->name('store');
        Route::post('escola/{school}/exportar', 'export')->name('export');
    });

    Route::get('livro-digital', [CredentialRegistryController::class, 'index'])->name('credential-registry.index');
    Route::post('livro-digital', [CredentialRegistryController::class, 'store'])->name('credential-registry.store');
    Route::get('livro-digital/atos', [InstitutionalSchoolRecordController::class, 'index'])->name('institutional-records.index');
    Route::post('livro-digital/atos/{school}/{kind}', [InstitutionalSchoolRecordController::class, 'store'])->name('institutional-records.store');
    Route::get('livro-digital/livros/{book}', [CredentialRegistryController::class, 'show'])->name('credential-registry.show');
    Route::post('livro-digital/livros/{book}/encerrar', [CredentialRegistryController::class, 'close'])->name('credential-registry.close');
    Route::post('livro-digital/livros/{book}/pdf', [CredentialRegistryController::class, 'export'])->name('credential-registry.export');
    Route::post('livro-digital/livros/{book}/backup', [CredentialRegistryController::class, 'backup'])->name('credential-registry.backup');
    Route::post('livro-digital/livros/{book}/assinado', [CredentialRegistryController::class, 'signBook'])->name('credential-registry.sign-book');
    Route::get('livro-digital/registros/{entry}', [CredentialRegistryController::class, 'entry'])->name('credential-registry.entry');
    Route::get('livro-digital/registros/{entry}/original', [CredentialRegistryController::class, 'original'])->name('credential-registry.original');
    Route::post('livro-digital/registros/{entry}/averbar', [CredentialRegistryController::class, 'annotate'])->name('credential-registry.annotate');
    Route::post('livro-digital/registros/{entry}/cancelar', [CredentialRegistryController::class, 'cancel'])->name('credential-registry.cancel');
    Route::post('livro-digital/registros/{entry}/assinado', [CredentialRegistryController::class, 'signed'])->name('credential-registry.signed');
    Route::post('livro-digital/registros/{entry}/via-fisica', [CredentialRegistryController::class, 'physical'])->name('credential-registry.physical');
    Route::post('livro-digital/registros/{entry}/novas-vias', [CredentialRegistryController::class, 'amendment'])->name('credential-registry.amendment');
    Route::post('livro-digital/registros/{entry}/entrega', [CredentialRegistryController::class, 'deliver'])->name('credential-registry.deliver');
    Route::get('livro-digital/arquivos/{file}', [CredentialRegistryController::class, 'file'])->name('credential-registry.files');
    Route::get('gestao/substituicoes', [ManagementSubstitutionController::class, 'index'])->name('management-substitutions.index');
    Route::post('gestao/substituicoes', [ManagementSubstitutionController::class, 'store'])->name('management-substitutions.store');
    Route::post('gestao/substituicoes/{substitution}/cancelar', [ManagementSubstitutionController::class, 'cancel'])->name('management-substitutions.cancel');
    Route::get('cursos', [TechnicalProgramController::class, 'index'])->name('courses.index');
    Route::get('cursos-livres/create', [FreeCourseController::class, 'create'])->name('free-courses.create');
    Route::post('cursos-livres', [FreeCourseController::class, 'store'])->name('free-courses.store');
    Route::get('cursos-livres/{freeCourse}/edit', [FreeCourseController::class, 'edit'])->name('free-courses.edit');
    Route::put('cursos-livres/{freeCourse}', [FreeCourseController::class, 'update'])->name('free-courses.update');
    Route::get('cursos-livres/{freeCourse}/pessoas', [FreeCourseController::class, 'people'])->name('free-courses.people');
    Route::get('cursos-livres/{freeCourse}/turmas-escolares/{class}/participantes', [FreeCourseController::class, 'classParticipants'])->name('free-courses.class-participants');
    Route::get('cursos-livres/{freeCourse}/turmas/create', [FreeCourseController::class, 'offeringCreate'])->name('free-courses.offerings.create');
    Route::post('cursos-livres/{freeCourse}/turmas', [FreeCourseController::class, 'offeringStore'])->name('free-courses.offerings.store');
    Route::get('cursos-livres/{freeCourse}/turmas/{offering}/edit', [FreeCourseController::class, 'offeringEdit'])->name('free-courses.offerings.edit');
    Route::put('cursos-livres/{freeCourse}/turmas/{offering}', [FreeCourseController::class, 'offeringUpdate'])->name('free-courses.offerings.update');
    Route::get('emissao-de-documentos/curso-livre/{offering}', [FreeCourseCertificateController::class, 'prepare'])->name('free-course-certificates.prepare');
    Route::get('emissao-de-documentos/curso-livre/{offering}/previa/{participant}', [FreeCourseCertificateController::class, 'preview'])->name('free-course-certificates.preview');
    Route::post('emissao-de-documentos/curso-livre/{offering}', [FreeCourseCertificateController::class, 'store'])->name('free-course-certificates.store');
    Route::get('certificados/arquivo/{document}/pdf', [CredentialArchiveController::class, 'pdf'])->name('credential-archive.pdf');
    Route::delete('certificados/arquivo/{document}', [CredentialArchiveController::class, 'destroy'])->name('credential-archive.destroy');
    Route::get('certificados/lotes/{batch}', [CredentialArchiveController::class, 'batch'])->name('credential-archive.batch');
    Route::get('certificados/lotes/{batch}/zip', [CredentialArchiveController::class, 'zip'])->name('credential-archive.zip');
    Route::get('cursos-tecnicos', [TechnicalProgramController::class, 'index'])->name('technical-programs.index');
    Route::get('cursos-tecnicos/create', [TechnicalProgramController::class, 'create'])->name('technical-programs.create');
    Route::post('cursos-tecnicos', [TechnicalProgramController::class, 'store'])->name('technical-programs.store');
    Route::get('cursos-tecnicos/{program}/edit', [TechnicalProgramController::class, 'edit'])->name('technical-programs.edit');
    Route::get('cursos-tecnicos/{program}/ofertas/{course}/turmas/{class}/documentos', [TechnicalProgramController::class, 'documents'])->name('technical-programs.documents');
    Route::post('cursos-tecnicos/{program}/ofertas/{course}/turmas/{class}/documentos', [TechnicalProgramController::class, 'storeDocument'])->name('technical-programs.documents.store');
    Route::put('cursos-tecnicos/{program}', [TechnicalProgramController::class, 'update'])->name('technical-programs.update');
    Route::prefix('emissao-de-documentos/turmas-tecnicas')->name('technical-class.')->controller(TechnicalClassController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('{class}/{course}', 'show')->name('show');
        Route::post('{class}/{course}/{enrollment}/{kind}', 'issue')->whereIn('kind', ['history', 'diploma'])->name('issue');
        Route::get('{class}/{course}/{enrollment}/{kind}/original', 'original')->whereIn('kind', ['history', 'diploma'])->name('original');
    });
    Route::get('emissao-de-documentos/tecnico/documentos/{document}/pdf', [TechnicalCredentialController::class, 'pdf'])->name('technical-credentials.pdf');
    Route::get('emissao-de-documentos/tecnico/{enrollment}/previa-pdf', [TechnicalCredentialController::class, 'preview'])->name('technical-credentials.preview');
    Route::get('emissao-de-documentos/tecnico/{enrollment}/historico-do-curso', [TechnicalCredentialController::class, 'courseHistory'])->name('technical-credentials.history.prepare');
    Route::post('emissao-de-documentos/tecnico/{enrollment}/historico-do-curso', [TechnicalCredentialController::class, 'courseHistory'])->name('technical-credentials.history.register');
    Route::get('emissao-de-documentos/tecnico/{enrollment}', [TechnicalCredentialController::class, 'prepare'])->name('technical-credentials.prepare');
    Route::post('emissao-de-documentos/tecnico/{enrollment}', [TechnicalCredentialController::class, 'store'])->name('technical-credentials.store');
    Route::get('emissao-de-documentos', [DocumentIssuanceController::class, 'index'])->name('document-issuance.index');
    Route::get('emissao-de-documentos/destinatarios', [DocumentIssuanceController::class, 'targets'])->name('document-issuance.targets');
    Route::get('emissao-de-documentos/emitir', [DocumentIssuanceController::class, 'issue'])->name('document-issuance.issue');

    Route::get('diarios', [TeacherDiaryController::class, 'index'])->name('teacher-diaries.index');
    Route::get('diarios/horario', [TeacherScheduleController::class, 'index'])->name('teacher-schedules.index');
    Route::get('diarios/horario/pdf', [TeacherScheduleController::class, 'pdf'])->name('teacher-schedules.pdf');
    Route::get('diarios/{schoolClass}/{component}', [TeacherDiaryController::class, 'show'])->name('teacher-diaries.show');
    Route::get('diarios/{schoolClass}/{component}/pdf', [TeacherDiaryController::class, 'print'])->name('teacher-diaries.pdf');
    Route::get('diarios/{schoolClass}/{component}/lista-chamada-pdf', [TeacherDiaryController::class, 'attendanceSheet'])->name('teacher-diaries.attendance-sheet.pdf');
    Route::put('diarios/{schoolClass}/{component}/notas', [TeacherDiaryController::class, 'updateGrades'])->name('teacher-diaries.grades.update');
    Route::get('diarios/{schoolClass}/{component}/frequencia', [TeacherDiaryController::class, 'attendance'])->name('teacher-diaries.attendance');
    Route::put('diarios/{schoolClass}/{component}/frequencia', [TeacherDiaryController::class, 'storeAttendanceBatch'])->name('teacher-diaries.attendance.batch-update');
    Route::get('diarios/{schoolClass}/{component}/conteudos', [TeacherDiaryController::class, 'contents'])->name('teacher-diaries.contents');
    Route::put('diarios/{schoolClass}/{component}/conteudos', [TeacherDiaryController::class, 'updateContents'])->name('teacher-diaries.contents.update');
    Route::post('diarios/{schoolClass}/{component}/confirmacao', [TeacherDiaryController::class, 'confirmPeriod'])->name('teacher-diaries.confirmation.confirm');
    Route::post('diarios/{schoolClass}/{component}/reabertura', [TeacherDiaryController::class, 'reopenPeriod'])->name('teacher-diaries.confirmation.reopen');
    Route::post('diarios/{schoolClass}/{component}/alertas', [TeacherDiaryController::class, 'storeAlert'])->name('teacher-diaries.alerts.store');
    Route::patch('diarios/alertas/{alert}/dispensar', [TeacherDiaryController::class, 'dismissAlert'])->name('teacher-diaries.alerts.dismiss');
    Route::delete('diarios/alertas/{alert}', [TeacherDiaryController::class, 'destroyAlert'])->name('teacher-diaries.alerts.destroy');
    Route::get('meu-diario', [StudentDiaryController::class, 'index'])->name('student-diaries.index');
    Route::get('meu-diario/{enrollment}/horario', [StudentDiaryController::class, 'schedule'])->name('student-diaries.schedule');
    Route::get('meu-diario/{enrollment}/horario-pdf', [StudentDiaryController::class, 'schedulePdf'])->name('student-diaries.schedule-pdf');
    Route::get('meu-diario/{enrollment}/{component}', [StudentDiaryController::class, 'show'])->name('student-diaries.show');

    Route::get('areas-curriculares/catalogo', [HistoryCurriculumCatalogController::class, 'index'])->name('history-curriculum.index');
    Route::post('areas-curriculares/catalogo', [HistoryCurriculumCatalogController::class, 'store'])->name('history-curriculum.store');
    Route::get('areas-curriculares/catalogo/{catalogComponent}/mesclar', [HistoryCurriculumCatalogController::class, 'mergeForm'])->name('history-curriculum.merge-form');
    Route::post('areas-curriculares/catalogo/{catalogComponent}/mesclar', [HistoryCurriculumCatalogController::class, 'merge'])->name('history-curriculum.merge');
    Route::get('areas-curriculares/catalogo/{catalogComponent}/usos', [HistoryCurriculumCatalogController::class, 'usages'])->name('history-curriculum.usages');
    Route::put('areas-curriculares/catalogo/{catalogComponent}/nome', [HistoryCurriculumCatalogController::class, 'rename'])->name('history-curriculum.rename');
    Route::put('areas-curriculares/catalogo/{catalogComponent}', [HistoryCurriculumCatalogController::class, 'update'])->name('history-curriculum.update');
    Route::delete('areas-curriculares/catalogo/{catalogComponent}', [HistoryCurriculumCatalogController::class, 'destroy'])->name('history-curriculum.destroy');
    Route::get('areas-curriculares/historicos', [KnowledgeAreaController::class, 'historicalUsages'])->name('knowledge-areas.historical-usages');
    Route::get('areas-curriculares/{area}/usos', [KnowledgeAreaController::class, 'usages'])->name('knowledge-areas.usages');
    Route::delete('areas-curriculares/{area}/componentes/{component}', [KnowledgeAreaController::class, 'detach'])->name('knowledge-areas.detach');
    Route::delete('areas-curriculares/{area}/vinculos', [KnowledgeAreaController::class, 'detachAll'])->name('knowledge-areas.detach-all');
    Route::delete('areas-curriculares/{area}', [KnowledgeAreaController::class, 'destroy'])->name('knowledge-areas.destroy');
    Route::get('areas-curriculares', [KnowledgeAreaController::class, 'index'])->name('knowledge-areas.index');
    Route::post('areas-curriculares', [KnowledgeAreaController::class, 'store'])->name('knowledge-areas.store');
    Route::put('areas-curriculares/{area}', [KnowledgeAreaController::class, 'update'])->name('knowledge-areas.update');

    Route::resource('anos-letivos', AcademicYearController::class)
        ->parameters(['anos-letivos' => 'academicYear'])
        ->names('academic-years')
        ->except(['index', 'create', 'store']);
    Route::patch('anos-letivos/{academicYear}/aprovar', [AcademicYearController::class, 'approve'])->name('academic-years.approve');
    Route::get('anos-letivos/{academicYear}/comprovantes-de-homologacao/{document}', [AcademicYearController::class, 'downloadApprovalDocument'])->whereNumber('document')->name('academic-years.approval-documents.download');
    Route::patch('anos-letivos/{academicYear}/fechar', [AcademicYearController::class, 'close'])->name('academic-years.close');
    Route::patch('anos-letivos/{academicYear}/reabrir', [AcademicYearController::class, 'reopen'])->name('academic-years.reopen');
    Route::get('anos-letivos/{academicYear}/fechamento', AcademicYearClosureController::class)->name('academic-years.closure');
    Route::get('anos-letivos/{academicYear}/calendario-pdf', AcademicCalendarPdfController::class)->name('academic-years.calendar-pdf');
    Route::get('anos-letivos/{academicYear}/matrizes-pdf', AcademicMatricesPdfController::class)->name('academic-years.matrices-pdf');
    Route::get('anos-letivos/{academicYear}/horarios-pdf', [SchoolClassSchedulePdfController::class, 'academicYear'])->name('academic-years.schedules-pdf');
    Route::get('anos-letivos/{academicYear}/resultados-finais-pdf', AcademicYearFinalResultsPdfController::class)->name('academic-years.final-results.pdf');
    Route::get('anos-letivos/{academicYear}/ata-consolidada', [AcademicYearFinalResultsPdfController::class, 'prepare'])->name('academic-years.final-results.prepare');
    Route::post('anos-letivos/{academicYear}/ata-consolidada', AcademicYearFinalResultsPdfController::class)->name('academic-years.final-results.register');
    Route::get('anos-letivos/{academicYear}/relatorio-frequencia-pdf', AcademicYearAttendanceReportPdfController::class)->name('academic-years.attendance-report.pdf');
    Route::get('anos-letivos/{academicYear}/periodos', [AcademicPeriodController::class, 'index'])->name('academic-years.periods.index');
    Route::post('anos-letivos/{academicYear}/periodos', [AcademicPeriodController::class, 'store'])->name('academic-years.periods.store');
    Route::put('anos-letivos/{academicYear}/periodos/{period}', [AcademicPeriodController::class, 'update'])->name('academic-years.periods.update');
    Route::put('anos-letivos/{academicYear}/periodos/{period}/configuracoes-diario', [AcademicPeriodController::class, 'updateDiarySettings'])->name('academic-years.periods.diary-settings.update');
    Route::post('anos-letivos/{academicYear}/periodos/{period}/consolidar-diarios', [AcademicPeriodController::class, 'consolidate'])->name('academic-years.periods.diaries.consolidate');
    Route::post('anos-letivos/{academicYear}/periodos/{period}/reabrir-diarios', [AcademicPeriodController::class, 'reopenConsolidation'])->name('academic-years.periods.diaries.reopen');
    Route::put('anos-letivos/{academicYear}/periodos/{period}/comportamento', [AcademicPeriodController::class, 'updateBehaviorGrades'])->name('academic-years.periods.behavior.update');
    Route::put('anos-letivos/{academicYear}/periodos/{period}/avaliacoes', [AcademicPeriodController::class, 'updateAssessmentRules'])->name('academic-years.periods.assessment-rules.update');
    Route::delete('anos-letivos/{academicYear}/periodos/{period}', [AcademicPeriodController::class, 'destroy'])->name('academic-years.periods.destroy');
    Route::get('anos-letivos/{academicYear}/calendario/estado', [CalendarDayController::class, 'state'])->name('academic-years.calendar.state');
    Route::post('anos-letivos/{academicYear}/dias', [CalendarDayController::class, 'store'])->name('academic-years.days.store');
    Route::delete('anos-letivos/{academicYear}/dias/{day}', [CalendarDayController::class, 'destroy'])->name('academic-years.days.destroy');
    Route::get('anos-letivos/{academicYear}/cursos/create', [AcademicCourseController::class, 'create'])->name('academic-years.courses.create');
    Route::post('anos-letivos/{academicYear}/cursos', [AcademicCourseController::class, 'store'])->name('academic-years.courses.store');
    Route::get('anos-letivos/{academicYear}/cursos/{course}/matriz-pdf', AcademicMatricesPdfController::class)->name('academic-years.courses.matrix-pdf');
    Route::post('anos-letivos/{academicYear}/cursos/{course}/duplicar', [AcademicCourseController::class, 'duplicate'])->name('academic-years.courses.duplicate');
    Route::get('anos-letivos/{academicYear}/cursos/{course}', [AcademicCourseController::class, 'show'])->name('academic-years.courses.show');
    Route::get('anos-letivos/{academicYear}/cursos/{course}/edit', [AcademicCourseController::class, 'edit'])->name('academic-years.courses.edit');
    Route::put('anos-letivos/{academicYear}/cursos/{course}/itinerario', [AcademicCourseController::class, 'updateItinerary'])->name('academic-years.courses.itinerary.update');
    Route::put('anos-letivos/{academicYear}/cursos/{course}', [AcademicCourseController::class, 'update'])->name('academic-years.courses.update');
    Route::delete('anos-letivos/{academicYear}/cursos/{course}', [AcademicCourseController::class, 'destroy'])->name('academic-years.courses.destroy');
    Route::post('anos-letivos/{academicYear}/cursos/{course}/componentes', [CurriculumComponentController::class, 'store'])->name('academic-years.courses.components.store');
    Route::get('anos-letivos/{academicYear}/cursos/{course}/componentes/{component}', [CurriculumComponentController::class, 'show'])->name('academic-years.courses.components.show');
    Route::put('anos-letivos/{academicYear}/cursos/{course}/componentes/{component}', [CurriculumComponentController::class, 'update'])->name('academic-years.courses.components.update');
    Route::delete('anos-letivos/{academicYear}/cursos/{course}/componentes/{component}', [CurriculumComponentController::class, 'destroy'])->name('academic-years.courses.components.destroy');
    Route::get('anos-letivos/{academicYear}/turmas/create', [SchoolClassController::class, 'create'])->name('academic-years.classes.create');
    Route::post('anos-letivos/{academicYear}/turmas', [SchoolClassController::class, 'store'])->name('academic-years.classes.store');
    Route::get('anos-letivos/{academicYear}/turmas/{class}', [SchoolClassController::class, 'show'])->name('academic-years.classes.show');
    Route::get('anos-letivos/{academicYear}/turmas/{class}/edit', [SchoolClassController::class, 'edit'])->name('academic-years.classes.edit');
    Route::put('anos-letivos/{academicYear}/turmas/{class}', [SchoolClassController::class, 'update'])->name('academic-years.classes.update');
    Route::delete('anos-letivos/{academicYear}/turmas/{class}', [SchoolClassController::class, 'destroy'])->name('academic-years.classes.destroy');
    Route::get('anos-letivos/{academicYear}/turmas/{class}/horarios', [SchoolClassScheduleController::class, 'index'])->name('academic-years.classes.schedules.index');
    Route::get('anos-letivos/{academicYear}/turmas/{class}/horarios-pdf', [SchoolClassSchedulePdfController::class, 'schoolClass'])->name('academic-years.classes.schedules.pdf');
    Route::post('anos-letivos/{academicYear}/turmas/{class}/horarios', [SchoolClassScheduleController::class, 'store'])->name('academic-years.classes.schedules.store');
    Route::delete('anos-letivos/{academicYear}/turmas/{class}/horarios/{schedule}', [SchoolClassScheduleController::class, 'destroy'])->name('academic-years.classes.schedules.destroy');
    Route::post('anos-letivos/{academicYear}/turmas/{class}/horarios/{schedule}/blocos', [SchoolClassScheduleController::class, 'storeSlot'])->name('academic-years.classes.schedules.slots.store');
    Route::put('anos-letivos/{academicYear}/turmas/{class}/horarios/{schedule}/blocos/{slot}', [SchoolClassScheduleController::class, 'updateSlot'])->name('academic-years.classes.schedules.slots.update');
    Route::delete('anos-letivos/{academicYear}/turmas/{class}/horarios/{schedule}/blocos/{slot}', [SchoolClassScheduleController::class, 'destroySlot'])->name('academic-years.classes.schedules.slots.destroy');
    Route::put('anos-letivos/{academicYear}/turmas/{class}/componentes/{classComponent}', [SchoolClassComponentController::class, 'update'])->name('academic-years.classes.components.update');
    Route::post('anos-letivos/{academicYear}/turmas/{class}/componentes/{classComponent}/substituicoes', [SchoolClassComponentController::class, 'storeSubstitution'])->name('academic-years.classes.components.substitutions.store');
    Route::delete('anos-letivos/{academicYear}/turmas/{class}/componentes/{classComponent}/substituicoes/{substitution}', [SchoolClassComponentController::class, 'destroySubstitution'])->name('academic-years.classes.components.substitutions.destroy');
    Route::get('matriculas', [StudentEnrollmentController::class, 'overview'])->name('enrollments.index');
    Route::get('matriculas/justificativas-de-ausencia', [AttendanceJustificationController::class, 'index'])->name('attendance-justifications.index');
    Route::post('matriculas/justificativas-de-ausencia', [AttendanceJustificationController::class, 'store'])->name('attendance-justifications.store');
    Route::get('matriculas/justificativas-de-ausencia/{justification}/editar', [AttendanceJustificationController::class, 'edit'])->name('attendance-justifications.edit');
    Route::put('matriculas/justificativas-de-ausencia/{justification}', [AttendanceJustificationController::class, 'update'])->name('attendance-justifications.update');
    Route::delete('matriculas/justificativas-de-ausencia/{justification}', [AttendanceJustificationController::class, 'destroy'])->name('attendance-justifications.destroy');
    Route::get('turmas/{class}/matriculas', [StudentEnrollmentController::class, 'index'])->name('classes.enrollments.index');
    Route::post('turmas/{class}/matriculas', [StudentEnrollmentController::class, 'store'])->name('classes.enrollments.store');
    Route::post('turmas/{class}/resultados-finais', [StudentEnrollmentController::class, 'calculateFinalResults'])->name('classes.final-results.calculate');
    Route::get('turmas/{class}/ficha-acompanhamento-pdf', [ClassAcademicDocumentsController::class, 'trackingSheet'])->name('classes.tracking-sheet.pdf');
    Route::get('turmas/{class}/alunos-responsaveis-pdf', [ClassAcademicDocumentsController::class, 'studentContacts'])->name('classes.student-contacts.pdf');
    Route::get('turmas/{class}/resultados-finais-pdf', ClassFinalResultsPdfController::class)->name('classes.final-results.pdf');
    Route::get('turmas/{class}/ata-de-resultados', [ClassFinalResultsPdfController::class, 'prepare'])->name('classes.final-results.prepare');
    Route::post('turmas/{class}/ata-de-resultados', ClassFinalResultsPdfController::class)->name('classes.final-results.register');
    Route::get('turmas/{class}/boletins-pdf', [ClassAcademicDocumentsController::class, 'reportCards'])->name('classes.report-cards.pdf');
    Route::get('turmas/{class}/atestados-frequencia-pdf', [ClassAcademicDocumentsController::class, 'attendanceCertificates'])->name('classes.attendance-certificates.pdf');
    Route::get('turmas/{class}/panorama-aprovacao-pdf', [ClassAcademicDocumentsController::class, 'approvalOverview'])->name('classes.approval-overview.pdf');
    Route::get('turmas/{class}/espelho-de-notas-pdf', [ClassAcademicDocumentsController::class, 'gradeMirror'])->name('classes.grade-mirror.pdf');
    Route::patch('matriculas/{enrollment}/data-ingresso', [StudentEnrollmentController::class, 'entryDate'])->name('enrollments.entry-date');
    Route::patch('matriculas/{enrollment}/ensino-religioso', [StudentEnrollmentController::class, 'religiousEducation'])->name('enrollments.religious-education');
    Route::patch('matriculas/{enrollment}/transferir', [StudentEnrollmentController::class, 'transfer'])->name('enrollments.transfer');
    Route::post('matriculas/{enrollment}/reclassificar', [StudentEnrollmentController::class, 'reclassify'])->name('enrollments.reclassify');
    Route::patch('matriculas/{enrollment}/cancelar', [StudentEnrollmentController::class, 'cancel'])->name('enrollments.cancel');
    Route::patch('matriculas/{enrollment}/desfazer-transferencia', [StudentEnrollmentController::class, 'restoreTransfer'])->name('enrollments.restore-transfer');
    Route::patch('matriculas/{enrollment}/desfazer-cancelamento', [StudentEnrollmentController::class, 'restoreCancellation'])->name('enrollments.restore-cancellation');
    Route::get('matriculas/{enrollment}/documentos', [StudentEnrollmentCertificateController::class, 'documents'])->name('enrollments.documents');
    Route::get('matriculas/{enrollment}/pdf', EnrollmentPdfController::class)->name('enrollments.pdf');
    Route::get('matriculas/{enrollment}/declaracao-matricula-pdf', [StudentEnrollmentCertificateController::class, 'enrollmentDeclaration'])->name('enrollments.enrollment-declaration.pdf');
    Route::get('matriculas/{enrollment}/declaracao-escolaridade-pdf', [StudentEnrollmentCertificateController::class, 'schoolingDeclaration'])->name('enrollments.schooling-declaration.pdf');
    Route::get('matriculas/{enrollment}/declaracao-conclusao-pdf', [StudentEnrollmentCertificateController::class, 'completionDeclaration'])->name('enrollments.completion-declaration.pdf');
    Route::get('matriculas/{enrollment}/atestado-frequencia-pdf', [StudentEnrollmentCertificateController::class, 'attendance'])->name('enrollments.attendance-certificate.pdf');
    Route::get('matriculas/{enrollment}/atestado-transferencia-pdf', [StudentEnrollmentCertificateController::class, 'transfer'])->name('enrollments.transfer-certificate.pdf');
    Route::get('matriculas/{enrollment}/atestado-transferencia-previa', [StudentEnrollmentCertificateController::class, 'transfer'])->name('enrollments.transfer-certificate.preview');
    Route::match(['get', 'post'], 'matriculas/{enrollment}/atestado-transferencia', [StudentEnrollmentCertificateController::class, 'transfer']);
    Route::get('matriculas/{enrollment}/certificado-ensino-medio', [StudentEnrollmentCertificateController::class, 'highSchoolCertificate'])->name('enrollments.high-school-certificate.prepare');
    Route::post('matriculas/{enrollment}/certificado-ensino-medio', [StudentEnrollmentCertificateController::class, 'highSchoolCertificate'])->name('enrollments.high-school-certificate.register');
    Route::match(['get', 'post'], 'matriculas/{enrollment}/transferencia-recebida', [SchoolRecordEvidenceController::class, 'receivedTransfer'])->name('enrollments.received-transfer');
    Route::match(['get', 'post'], 'matriculas/{enrollment}/processo-especial', [SchoolRecordEvidenceController::class, 'specialProcess'])->name('enrollments.special-process');
    Route::get('matriculas/{enrollment}/boletim', [StudentReportCardController::class, 'show'])->name('enrollments.report-card.show');
    Route::get('matriculas/{enrollment}/boletim-pdf', [StudentReportCardController::class, 'pdf'])->name('enrollments.report-card.pdf');
    Route::get('matriculas/{enrollment}/situacao-academica-pdf', [StudentReportCardController::class, 'progressPdf'])->name('enrollments.progress.pdf');
    Route::get('matriculas/{enrollment}/ficha-individual-pdf', [StudentReportCardController::class, 'individualRecordPdf'])->name('enrollments.individual-record.pdf');
    Route::get('matriculas/{enrollment}/ficha-origem', [StudentPeriodConvalidationController::class, 'sheet'])->name('enrollments.origin-sheet');
    Route::post('matriculas/{enrollment}/ficha-origem', [StudentPeriodConvalidationController::class, 'storeSheet'])->name('enrollments.origin-sheet.store');
    Route::post('matriculas/{enrollment}/convalidacoes', [StudentPeriodConvalidationController::class, 'store'])->name('enrollments.convalidations.store');
    Route::delete('matriculas/{enrollment}/convalidacoes/{convalidation}', [StudentPeriodConvalidationController::class, 'destroy'])->name('enrollments.convalidations.destroy');

    Route::get('recados', [AnnouncementController::class, 'index'])->name('announcements.index');
    Route::post('recados', [AnnouncementController::class, 'store'])->name('announcements.store');
    Route::get('recados/{announcement}/editar', [AnnouncementController::class, 'edit'])->name('announcements.edit');
    Route::put('recados/{announcement}', [AnnouncementController::class, 'update'])->name('announcements.update');
    Route::delete('recados/{announcement}', [AnnouncementController::class, 'destroy'])->name('announcements.destroy');

    Route::get('auditoria/erros', [UserOperationFailureController::class, 'index'])->name('operation-failures.index');
    Route::get('auditoria', [AuditLogController::class, 'index'])->name('audit-logs.index');
    Route::patch('auditoria/fuso-horario', [AuditLogController::class, 'updateTimezone'])->name('audit-logs.timezone.update');
    Route::get('auditoria/{auditLog}/grupo', [AuditLogController::class, 'group'])->name('audit-logs.group');
    Route::get('auditoria/{auditLog}', [AuditLogController::class, 'show'])->name('audit-logs.show');

    Route::get('relatorios/{type}/excel', [ReportController::class, 'excel'])->name('reports.excel');
    Route::get('relatorios/{type}/pdf', [ReportController::class, 'pdf'])->name('reports.pdf');
});

$logout = function () {
    auth()->logout();

    request()->session()->invalidate();
    request()->session()->regenerateToken();

    return redirect()->route('login');
};

Route::post('/logout', $logout)->middleware('auth')->name('logout');
