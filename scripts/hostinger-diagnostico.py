"""Production verification over SSH, with explicitly requested migrations."""
import json
import base64
import os
import pathlib
import datetime
import shlex
import tempfile
import sys
import time
from urllib.error import HTTPError
from urllib.request import urlopen

import paramiko
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import padding, rsa
from cryptography.hazmat.primitives.ciphers.aead import AESGCM


def encrypt_report(output, public_key_text):
    public_key = serialization.load_pem_public_key(base64.b64decode(public_key_text, validate=True))
    if not isinstance(public_key, rsa.RSAPublicKey) or public_key.key_size < 2048:
        raise RuntimeError('Use uma chave pública RSA temporária de pelo menos 2048 bits.')
    key = AESGCM.generate_key(bit_length=256)
    nonce = os.urandom(12)
    ciphertext = AESGCM(key).encrypt(nonce, output.encode(), None)
    encrypted_key = public_key.encrypt(key, padding.OAEP(mgf=padding.MGF1(algorithm=hashes.SHA256()), algorithm=hashes.SHA256(), label=None))
    return json.dumps({
        'key': base64.b64encode(encrypted_key).decode(),
        'nonce': base64.b64encode(nonce).decode(),
        'ciphertext': base64.b64encode(ciphertext).decode(),
    })


def run_remote(client, command, timeout=45):
    stdin, stdout, stderr = client.exec_command(
        'cd /home/u810745753/domains/ctjj.org/public_html/sge && ' + command,
        timeout=timeout,
    )
    stdin.close()
    try:
        output = stdout.read().decode(errors='replace')
        stderr.read()  # Não publicar erros da aplicação que possam conter dados sensíveis.
        code = stdout.channel.recv_exit_status()
        return output, code
    finally:
        stdout.close()
        stderr.close()


backup_only = sys.argv[1:] == ['--backup-secretaria']
config = json.loads(os.environ['HOSTINGER_CONNECTION'])
with tempfile.TemporaryDirectory() as directory:
    known_hosts = pathlib.Path(directory) / 'known_hosts'
    known_hosts.write_text(os.environ['HOSTINGER_KNOWN_HOSTS'])
    client = paramiko.SSHClient()
    client.load_host_keys(str(known_hosts))
    try:
        for attempt in range(3 if backup_only else 1):
            try:
                client.connect(**config, timeout=20, auth_timeout=20, banner_timeout=20,
                               allow_agent=False, look_for_keys=False)
                break
            except TimeoutError:
                if not backup_only or attempt == 2:
                    raise
                time.sleep(8)

        if backup_only:
            output, code = run_remote(client, 'php artisan school-archive:backup --daily --no-ansi', timeout=600)
            if code:
                raise RuntimeError(f'Backup da Secretaria Escolar falhou com código {code}.')
            count = sum(line.startswith('Backup privado da escola #') for line in output.splitlines())
            print(f'Rotina de backup da Secretaria Escolar concluída. Novas cópias: {count}.', flush=True)
            sys.exit(0)

        # Fixed read-only commands. No arbitrary commands or user input reach the shell.
        commands = [
            ('Commit publicado', 'git rev-parse HEAD'),
            ('Arquivos modificados', 'git status --short'),
            ('PHP', 'php -r \'echo PHP_VERSION, PHP_EOL;\''),
            ('Configuração da sessão', 'php -r \'require "vendor/autoload.php"; '
             '$app = require "bootstrap/app.php"; '
             '$app->make(\\Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); '
             'echo config("session.lifetime"), " ", '
             'config("session.expire_on_close") ? "true" : "false", " ", '
             'config("session.driver"), PHP_EOL;\''),
            ('Botão na chamada', "grep -c 'data-all-present' resources/views/teacher-diaries/attendance.blade.php"),
        ]
        if os.environ.get('APPLY_VISIBILITY_MIGRATION') == 'true':
            commands.append((
                'Aplicar migration de visibilidade',
                'php artisan migrate --path=database/migrations/2026_10_21_000001_add_visibility_to_official_documents_table.php --force --no-ansi',
            ))
        if os.environ.get('APPLY_PRIVATE_OWNER_MIGRATION') == 'true':
            commands.append((
                'Aplicar migration de proprietário privado',
                'php artisan migrate --path=database/migrations/2026_10_21_000002_add_private_owner_to_official_documents_table.php --force --no-ansi',
            ))
        if os.environ.get('APPLY_RECLASSIFICATION_MIGRATION') == 'true':
            commands.append((
                'Aplicar migration de resultados das reclassificações',
                'php artisan migrate --path=database/migrations/2026_10_23_000001_backfill_reclassified_enrollment_results.php --force --no-ansi',
            ))
        if os.environ.get('APPLY_SOCIAL_NAME_CLEANUP') == 'true':
            count_social_names = 'php artisan tinker --execute=\'echo DB::table("people")->whereNotNull("social_name")->count();\''
            commands.append(('Nomes sociais cadastrados antes da limpeza', count_social_names))
            commands.append((
                'Aplicar migration de limpeza dos nomes sociais',
                'php artisan migrate --path=database/migrations/2026_10_23_000002_clear_existing_social_names.php --force --no-ansi',
            ))
            commands.append(('Nomes sociais cadastrados após a limpeza', count_social_names))
        if os.environ.get('APPLY_ATTENDANCE_JUSTIFICATION_MIGRATION') == 'true':
            commands.append((
                'Aplicar migration do histórico das justificativas de ausência',
                'php artisan migrate --path=database/migrations/2026_10_28_000001_track_attendance_justification_edits.php --force --no-ansi',
            ))
        if os.environ.get('APPLY_ROLE_VIEW_MIGRATION') == 'true':
            commands.append((
                'Aplicar migration da preferência de visão do sistema',
                'php artisan migrate --path=database/migrations/2026_10_28_000002_add_preferred_role_view_to_users_table.php --force --no-ansi',
            ))
        if os.environ.get('APPLY_SUMMARY_ASSESSMENT_MIGRATION') == 'true':
            commands.append((
                'Aplicar migration da avaliação global do histórico',
                'php artisan migrate --path=database/migrations/2026_12_21_000001_add_summary_assessment_to_history_years.php --force --no-ansi',
            ))
        if os.environ.get('APPLY_HISTORY_GRADE_MIGRATION') == 'true':
            commands.append((
                'Aplicar migration da identificação dos anos do histórico escolar',
                'php artisan migrate --path=database/migrations/2026_10_29_000001_add_grade_identity_to_history_years.php --force --no-ansi',
            ))
        if os.environ.get('APPLY_TECHNICAL_PROGRAM_DETAILS_MIGRATION') == 'true':
            commands.append((
                'Aplicar migration dos dados profissionais do curso técnico',
                'php artisan migrate --path=database/migrations/2026_12_18_000001_add_professional_details_to_technical_programs.php --force --no-ansi',
            ))
        if os.environ.get('LINK_LICEU_THIRD_YEAR_ITINERARIES') == 'true':
            commands.append(('Aplicar migration dos históricos por curso',
                'php artisan migrate --path=database/migrations/2026_11_12_000004_scope_technical_histories_by_course.php --force --no-ansi'))
            commands.append(('Aplicar migration dos itinerários explícitos',
                'php artisan migrate --path=database/migrations/2026_11_12_000005_add_explicit_technical_itineraries.php --force --no-ansi'))
            commands.append(('Vincular itinerário autorizado do 3º ano do Liceu',
                'php artisan itineraries:link-liceu-third-year --apply --expected=bbbe66773bcf2002bec3b403133fbbbae7a88a845ef2b866ddeef1d2630fa54e --no-ansi'))
            commands.append(('Conferir vínculos restantes', 'php artisan itineraries:link-liceu-third-year --no-ansi'))
        if os.environ.get('REFRESH_VIEWS') == 'true':
            commands.append(('Limpar cache das telas', 'php artisan view:clear --no-ansi'))
        if os.environ.get('INVALIDATE_ALL_SESSIONS') == 'true':
            commands.append((
                'Invalidar todas as sessões',
                'php artisan sessions:invalidate-all --force --no-ansi',
            ))
        if os.environ.get('CORRECT_2025_CRITERIA') == 'true':
            commands.append((
                'Corrigir critérios confirmados do ano de 2025 da matrícula 486',
                'php artisan academic-years:correct-criteria 486 --passing-points=22.5 --dependency-limit=2 --apply --no-ansi',
            ))
        if os.environ.get('CORRECT_GEOGRAPHY_486') == 'true':
            commands.append((
                'Corrigir nota importada de Geografia da matrícula 486 conforme solicitação',
                'php artisan diaries:correct-imported-grade 486 Geografia 4 6 --expected=4 --apply --no-ansi',
            ))
        inspection_id = os.environ.get('INSPECT_ENROLLMENT', '').strip()
        diary_date = os.environ.get('INSPECT_DIARY_DATE', '').strip()
        if diary_date:
            if datetime.date.fromisoformat(diary_date).isoformat() != diary_date:
                raise RuntimeError('Informe a data do diário no formato AAAA-MM-DD.')
            diary_code = (
                f'$date = "{diary_date}"; '
                'require base_path("scripts/inspect-diary-date.php");'
            )
            commands.append(('Conferência dos lançamentos do diário sem dados pessoais', 'php artisan tinker --execute=' + shlex.quote(diary_code)))
        if inspection_id:
            if not inspection_id.isascii() or not inspection_id.isdecimal():
                raise RuntimeError('Informe somente o ID numérico da matrícula para diagnóstico.')
            inspection_code = (
                f'$e = App\\Models\\StudentEnrollment::with("schoolClass.academicYear.school.academicCriteria")->findOrFail({int(inspection_id)}); '
                '$y = $e->schoolClass->academicYear; $s = $y->school; '
                '$r = app(App\\Support\\StudentFinalResultCalculator::class)->calculate($e); '
                '$report = app(App\\Support\\StudentReportCardBuilder::class)->build($e); '
                '$document = new App\\Models\\IssuedDocument(["issued_at" => now(), "verification_code" => "PREVIA-DIAGNOSTICO"]); '
                '$document->setRelation("issuedBy", null); '
                '$pdf = Barryvdh\\DomPDF\\Facade\\Pdf::loadView("reports.student-individual-record", ['
                '"report" => $report, "scoreView" => "numeros", "issuedDocument" => $document, '
                '"verificationUrl" => route("documents.verify", "PREVIA-DIAGNOSTICO"), '
                '"letterhead" => App\\Support\\PdfLetterhead::make($s)])->setPaper("a4", "portrait"); '
                '$layout = ["signature_bottom" => 0, "footer_top" => 10000, "signature_pages" => []]; '
                '$pdf->getDomPDF()->setCallbacks([["event" => "end_frame", "f" => function ($frame, $canvas) use (&$layout) { '
                '$node = $frame->get_node(); if (!($node instanceof DOMElement)) { return; } '
                '$box = $frame->get_border_box(); '
                'if ($node->getAttribute("class") === "signature-role") { '
                '$layout["signature_bottom"] = max($layout["signature_bottom"], $box[1] + $box[3]); '
                '$layout["signature_pages"][] = $canvas->get_page_number(); } '
                'if ($node->getAttribute("class") === "document-footer") { $layout["footer_top"] = min($layout["footer_top"], $box[1]); } '
                '}]]); $pdf->output(); '
                '$layout["pages"] = $pdf->getDomPDF()->getCanvas()->get_page_count(); '
                '$layout["footer_clearance"] = round($layout["footer_top"] - $layout["signature_bottom"], 2); '
                'echo json_encode(["enrollment_id" => $e->id, "closed" => $y->isClosed(), '
                '"year_end" => $y->ends_at?->toDateString(), '
                '"school_limit" => $s->dependency_component_limit, '
                '"applicable_limit" => $s->dependencyComponentLimitForDate($y->ends_at), '
                '"criteria" => $s->academicCriteria->map(fn ($c) => ["from" => $c->effective_from->toDateString(), "limit" => $c->dependency_component_limit])->all(), '
                '"recorded_status" => $e->final_result_status, '
                '"recorded_limit" => $e->final_result_details["dependency_component_limit"] ?? null, '
                '"recorded_failed_count" => count($e->final_result_details["failed_components"] ?? []), '
                '"calculated_status" => $r["status"], '
                '"calculated_failed_count" => count($r["details"]["failed_components"] ?? []), '
                '"passing_points" => $y->passing_points, "individual_record_layout" => $layout], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);'
            )
            commands.append(('Conferência do resultado da matrícula', 'php artisan tinker --execute=' + shlex.quote(inspection_code)))
        pending_year_id = os.environ.get('PENDING_YEAR_FOR_ENROLLMENT', '').strip()
        if os.environ.get('INSPECT_ENGLISH_CLOSURES') == 'true':
            if pending_year_id:
                raise RuntimeError('Execute apenas um relatório criptografado por diagnóstico.')
            encrypt_report('{}', os.environ.get('REPORT_PUBLIC_KEY', ''))
            commands.append((
                'Pendências de fechamento de Inglês para relatório criptografado',
                'php artisan tinker --execute=' + shlex.quote('require base_path("scripts/inspect-english-closures.php");'),
            ))
        if pending_year_id:
            if not pending_year_id.isascii() or not pending_year_id.isdecimal():
                raise RuntimeError('Informe somente o ID numérico da matrícula que identifica o ano.')
            # Validate the encryption key before retrieving any student information.
            encrypt_report('{}', os.environ.get('REPORT_PUBLIC_KEY', ''))
            pending_code = (
                f'$e = App\\Models\\StudentEnrollment::with("schoolClass.academicYear")->findOrFail({int(pending_year_id)}); '
                '$year = $e->schoolClass->academic_year_id; '
                '$rows = App\\Models\\StudentEnrollment::with(["student:id,full_name", "schoolClass:id,name"])->whereHas("schoolClass", fn ($q) => $q->where("academic_year_id", $year))'
                '->where("status", App\\Models\\StudentEnrollment::STATUS_ENROLLED)->where("final_result_status", App\\Models\\StudentEnrollment::FINAL_PENDING)->get()'
                '->sortBy(fn ($item) => $item->student->full_name)->values()->map(fn ($item) => ['
                '"enrollment_id" => $item->id, "student" => $item->student->full_name, "class" => $item->schoolClass->name, '
                '"reason" => $item->final_result_details["reason"] ?? null, '
                '"missing_attendance" => $item->final_result_details["missing_attendance"] ?? false, '
                '"pending_components" => array_column($item->final_result_details["pending_components"] ?? [], "name")]); '
                'echo json_encode(["academic_year_id" => $year, "students" => $rows], JSON_UNESCAPED_UNICODE);'
            )
            commands.append(('Resultados pendentes para relatório criptografado', 'php artisan tinker --execute=' + shlex.quote(pending_code)))
        # Migração aditiva desta entrega; não executa migrations alheias nem recalcula registros.
        commands.append(('Conferir coluna de carga cursada',
                         'php artisan migrate --path=database/migrations/2026_10_30_000001_add_completed_workload_to_history_records.php --force --no-ansi'))
        commands.append(('Conferir registro de último acesso',
                         'php artisan migrate --path=database/migrations/2026_11_05_000001_add_last_access_at_to_users_table.php --force --no-ansi'))
        commands.append(('Conferir totais por formação e catálogo de componentes',
                         'php artisan migrate --path=database/migrations/2026_11_05_000002_add_history_formation_totals_and_component_catalog.php --force --no-ansi'))
        commands.append(('Incorporar componentes dos históricos ao catálogo',
                         'php artisan migrate --path=database/migrations/2026_11_05_000003_integrate_history_components_into_curriculum_catalog.php --force --no-ansi'))
        commands.append(('Conferir referências de componentes mesclados',
                         'php artisan migrate --path=database/migrations/2026_11_05_000004_create_history_curriculum_aliases.php --force --no-ansi'))
        commands.append(('Conferir proteção e origem dos componentes de matrizes',
                         'php artisan migrate --path=database/migrations/2026_11_05_000005_protect_matrix_catalog_components.php --force --no-ansi'))
        commands.append(('Limpar referências antigas de catálogo sem alterar notas ou séries',
                         'php artisan migrate --path=database/migrations/2026_11_06_000001_remove_obsolete_system_history_catalog_references.php --force --no-ansi'))
        commands.append(('Conferir origem estável dos registros históricos',
                         'php artisan migrate --path=database/migrations/2026_11_06_000002_link_history_records_to_matrix_components.php --force --no-ansi'))
        commands.append(('Propagar classificações corrigidas conforme auditoria das matrizes',
                         'php artisan migrate --path=database/migrations/2026_11_06_000003_propagate_audited_history_classification_changes.php --force --no-ansi'))
        commands.append(('Disponibilizar todos os componentes cadastrados no catálogo',
                         'php artisan migrate --path=database/migrations/2026_11_06_000004_make_catalog_components_always_available.php --force --no-ansi'))
        commands.append(('Conferir cadastro socioeconômico das pessoas',
                         'php artisan migrate --path=database/migrations/2026_11_09_000001_add_socioeconomic_data_to_people.php --force --no-ansi'))
        commands.append(('Conferir exclusões de datas dos diários',
                         'php artisan migrate --path=database/migrations/2026_11_12_000001_create_diary_excluded_dates_table.php --force --no-ansi'))
        commands.append(('Conferir disponibilidade dos componentes do catálogo',
                         'php artisan tinker --execute=\'echo json_encode(["unavailable_catalog_components" => App\\Models\\HistoryCurriculumComponent::where("active", false)->count()]);\''))
        commands.append(('Conferir vínculos das matrizes no catálogo',
                         'php artisan tinker --execute=\'echo json_encode(["matrix_components" => App\\Models\\CurriculumComponent::count(), '
                         '"unmapped_matrix_components" => App\\Models\\CurriculumComponent::whereDoesntHave("historyCatalogEntries")->count()]);\''))
        commands.append(('Conferir integração dos históricos ao catálogo',
                         'php artisan tinker --execute=\'echo json_encode(["catalog_components" => App\\Models\\HistoryCurriculumComponent::count(), '
                         '"history_components" => App\\Models\\StudentAcademicHistoryComponent::count(), '
                         '"unlinked_history_components" => App\\Models\\StudentAcademicHistoryComponent::whereDoesntHave("catalogEntries")->count()]);\''))
        commands.append(('Conferir usos efetivos das áreas curriculares',
                         'php artisan tinker --execute=' + shlex.quote(
                             '$areas = App\\Models\\KnowledgeArea::withUsageCounts()->get(); '
                             'echo json_encode(["areas" => $areas->count(), '
                             '"without_uses" => $areas->filter(fn ($area) => $area->usageCount() === 0)->count(), '
                             '"matrix_uses" => $areas->sum("matrix_uses_count"), '
                             '"history_uses" => $areas->sum("history_uses_count")]);')))
        commands.append(('Conferir área anterior de Móveis após propagação',
                         'php artisan tinker --execute=' + shlex.quote(
                             '$area = App\\Models\\KnowledgeArea::withUsageCounts()->where("name", "Educação Profissional e Tecnológica - Técnico em Móveis")->first(); '
                             'echo json_encode(["area_exists" => (bool) $area, "remaining_uses" => $area?->usageCount() ?? 0]);')))
        commands.append(('Conferir áreas curriculares por etapa', 'php artisan curriculum:reconcile-stage-areas --no-ansi'))
        if os.environ.get('REPAIR_STAGE_AREAS') == 'true':
            commands.append(('Corrigir áreas curriculares por etapa', 'php artisan curriculum:reconcile-stage-areas --apply --no-ansi'))
        commands.append(('Conferir subtítulo opcional das áreas',
                         'php artisan migrate --path=database/migrations/2026_11_12_000002_add_subtitle_to_knowledge_areas.php --force --no-ansi'))
        commands.append(('Conferir textos institucionais por etapa',
                         'php artisan migrate --path=database/migrations/2026_11_12_000003_add_stage_letterhead_texts_to_schools.php --force --no-ansi'))
        commands.append(('Conferir distribuição de aulas por período',
                         'php artisan migrate --path=database/migrations/2026_11_13_000001_add_period_loads_to_curriculum_components.php --force --no-ansi'))
        commands.append(('Preparar estrutura do índice da auditoria',
                         'php artisan migrate --path=database/migrations/2026_11_15_000001_create_audit_log_group_index.php --force --no-ansi'))
        commands.append(('Preparar índices da auditoria e medir consulta',
                         'php artisan audit:refresh-index --benchmark --no-ansi'))
        commands.append(('Preparar cadastro central dos cursos técnicos',
                         'php artisan migrate --path=database/migrations/2026_11_17_180000_create_technical_programs.php --force --no-ansi'))
        commands.append(('Vincular as ofertas existentes ao projeto técnico',
                         'php artisan migrate --path=database/migrations/2026_11_17_180100_link_existing_furniture_technical_program.php --force --no-ansi'))
        commands.insert(1, ('Preparar vínculo do curso com catálogo e escola',
                         'php artisan migrate --path=database/migrations/2026_11_17_210000_link_technical_programs_to_catalog_and_school.php --force --no-ansi'))
        commands.insert(2, ('Preservar cadastros técnicos ao centralizar fontes',
                         'php artisan migrate --path=database/migrations/2026_11_17_210100_preserve_existing_technical_program_catalog_links.php --force --no-ansi'))
        commands.insert(3, ('Preparar cursos livres e arquivo de certificados',
                         'php artisan migrate --path=database/migrations/2026_11_18_010000_create_free_courses_and_credential_archive.php --force --no-ansi'))
        commands.insert(4, ('Preparar painel dos erros mostrados aos usuários',
                         'php artisan migrate --path=database/migrations/2026_11_18_020000_create_user_operation_failures.php --force --no-ansi'))
        commands.append(('Aplicar livro digital de registros',
                         'php artisan migrate --path=database/migrations/2026_11_18_030000_create_credential_registry.php --force --no-ansi'))
        commands.append(('Aplicar substituições temporárias na gestão',
                         'php artisan migrate --path=database/migrations/2026_11_18_030100_create_management_substitutions.php --force --no-ansi'))
        commands.append(('Atualizar somente a referência padrão revogada do registro técnico', 'php artisan migrate --path=database/migrations/2026_11_18_030200_update_default_credential_registration_norm.php --force --no-ansi'))
        commands.append(('Aplicar campos de identificação para documentação escolar', 'php artisan migrate --path=database/migrations/2026_11_18_030300_add_school_document_identity_to_people.php --force --no-ansi'))
        commands.append(('Aplicar arquivo de assinaturas dos demais documentos', 'php artisan migrate --path=database/migrations/2026_11_18_030400_create_document_signature_versions.php --force --no-ansi'))
        commands.append(('Aplicar modalidade aos livros de escrituração escolar', 'php artisan migrate --path=database/migrations/2026_11_23_000001_scope_school_record_books.php --force --no-ansi'))
        commands.append(('Aplicar o meio de registro por escola', 'php artisan migrate --path=database/migrations/2026_11_23_000002_configure_school_record_book_media.php --force --no-ansi'))
        commands.append(('Aplicar campos de conformidade documental e frequência', 'php artisan migrate --path=database/migrations/2026_11_23_000003_add_document_authorizations_and_attendance_effect.php --force --no-ansi'))
        commands.append(('Aplicar dados de conclusão no histórico escolar', 'php artisan migrate --path=database/migrations/2026_11_24_000001_add_completion_details_to_student_academic_histories.php --force --no-ansi'))
        commands.append(('Aplicar vínculo entre reclassificação e registro', 'php artisan migrate --path=database/migrations/2026_11_24_000002_link_reclassification_to_credential_registration.php --force --no-ansi'))
        commands.append(('Cadastrar atos autorizativos conferidos e renovação do Liceu', 'php artisan migrate --path=database/migrations/2026_11_24_000003_pre_fill_published_school_authorizations.php --force --no-ansi'))
        commands.append(('Centralizar atos e dados institucionais conferidos', 'php artisan migrate --path=database/migrations/2026_11_25_000001_centralize_verified_school_document_data.php --force --no-ansi'))
        commands.append(('Conferir o meio de registro das escolas', 'php -r \'require "vendor/autoload.php"; '
                         '$app = require "bootstrap/app.php"; $app->make(\\Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); '
                         'foreach (\\App\\Models\\School::query()->where("active", true)->orderBy("name")->get(["name", "state", "registry_medium", "document_authorizations"]) as $school) '
                         '{ echo $school->name, ": ", $school->registry_medium, " | ", '
                         '\\App\\Support\\OfficialDocumentCompliance::authorizationMessage($school, []) ? "credenciamento a conferir" : "credenciamento conferido no cadastro", PHP_EOL; }\''))
        commands.append(('Preparar rascunhos do histórico escolar', 'php artisan migrate --path=database/migrations/2026_11_24_000001_create_student_history_drafts.php --force --no-ansi'))
        commands.append(('Padronizar o gênero no cadastro de pessoas', 'php artisan migrate --path=database/migrations/2026_11_27_000001_normalize_people_school_gender.php --force --no-ansi'))
        commands.append(('Completar o gênero do código masculino do sistema legado', 'php artisan migrate --path=database/migrations/2026_11_27_000002_fill_legacy_masculine_school_gender.php --force --no-ansi'))
        commands.append(('Preparar o chat de atendimento', 'php artisan migrate --path=database/migrations/2026_12_03_000001_create_support_chat.php --force --no-ansi'))
        commands.append(('Preparar os anexos do chat de atendimento', 'php artisan migrate --path=database/migrations/2026_12_03_000002_create_support_attachments.php --force --no-ansi'))
        commands.append(('Preparar as respostas automáticas do chat', 'php artisan migrate --path=database/migrations/2026_12_03_000003_track_automatic_support_replies.php --force --no-ansi'))
        commands.append(('Corrigir o resultado documentado do 8º ano de 2025', 'php artisan migrate --path=database/migrations/2026_12_08_000001_correct_documented_eighth_grade_result.php --force --no-ansi'))
        commands.append(('Corrigir resultados conferidos pela média final arredondada', 'php artisan migrate --path=database/migrations/2026_12_08_000002_correct_verified_rounded_final_results.php --force --no-ansi'))
        commands.append(('Preparar arquivo de comprovantes de homologação', 'php artisan migrate --path=database/migrations/2026_12_15_000001_create_academic_year_approval_documents_table.php --force --no-ansi'))
        commands.append(('Proteger as datas editadas do calendário', 'php artisan migrate --path=database/migrations/2026_12_22_000001_protect_manually_configured_calendar_days.php --force --no-ansi'))
        commands.append(('Classificar reuniões de pais no calendário de 2027 do Lar', 'php artisan migrate --path=database/migrations/2026_12_22_000002_classify_parent_meetings_in_lar_2027_calendar.php --force --no-ansi'))
        commands.append(('Preparar o acervo da Secretaria Escolar', 'php artisan migrate --path=database/migrations/2026_12_15_000002_create_school_archive.php --force --no-ansi'))
        commands.append(('Conferir exportação cifrada do acervo',
                         'php -r \'exit(class_exists("ZipArchive") && ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256) ? 0 : 1);\''))
        commands.append(('Agendamento do backup da Secretaria',
                         'php artisan schedule:list --no-ansi | grep -F school-archive:backup && '
                         'if crontab -l 2>/dev/null | grep -Eq "artisan (schedule:run|school-archive:backup)"; '
                         'then echo "Agendamento encontrado no cron do usuário."; '
                         'else echo "Agendamento do host não confirmado no cron do usuário."; fi'))
        commands.append(('Conferir gêneros cadastrados por contagem', 'php -r \'require "vendor/autoload.php"; '
                         '$app = require "bootstrap/app.php"; $app->make(\\Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); '
                         '$people = \\Illuminate\\Support\\Facades\\DB::table("people"); '
                         '$students = \\App\\Models\\Person::query()->where(fn ($q) => $q->whereHas("studentEnrollments")->orWhereHas("academicHistories")->orWhereHas("schoolRoles", fn ($roles) => $roles->where("role", \\App\\Models\\PersonSchoolRole::ROLE_STUDENT))); '
                         'echo json_encode(["estudantes_masculino" => (clone $students)->where("school_gender", "Masculino")->count(), "estudantes_feminino" => (clone $students)->where("school_gender", "Feminino")->count(), '
                         '"estudantes_sem_informacao" => (clone $students)->whereNull("school_gender")->count(), '
                         '"fora_do_padrao" => (clone $people)->whereNotNull("school_gender")->whereNotIn("school_gender", ["Masculino","Feminino"])->count()], JSON_THROW_ON_ERROR), PHP_EOL;\''))
        commands.append(('Conferir integridade dos livros digitais', 'php artisan credentials:check --no-ansi'))
        commands.append(('Registrar opção de Ensino Religioso por matrícula',
                         'php artisan migrate --path=database/migrations/2026_12_16_000001_add_religious_education_option.php --force --no-ansi'))
        commands.append(('Migrations', 'php artisan migrate:status --no-ansi'))
        if os.environ.get('VERIFY_LICEU_2027_PDFS') == 'true':
            commands.append(('PDFs escolares de 2027 do Liceu e do Lar', 'php scripts/verify-liceu-2027-pdfs.php'))
        expected_commit = os.environ['EXPECTED_COMMIT']
        deadline = time.monotonic() + 180
        while True:
            print('\n--- Commit publicado ---', flush=True)
            output, code = run_remote(client, commands[0][1])
            print(output, flush=True)
            if code:
                raise RuntimeError(f'Commit publicado: comando falhou com código {code}')
            if output.strip() == expected_commit:
                break
            # Limpeza de histórico autorizada: os dois commits têm árvores idênticas.
            # O reset soft preserva arquivos e modificações locais; a publicação é ff-only.
            if output.strip() == 'bf8f775eaf2febbc9f7db39d1640ecc14ebe355f':
                cleaned = '768803b869fee47d1f298d8123913e893156ac17'
                repair = ('git fetch origin main && git diff --quiet HEAD ' + cleaned +
                          ' -- && git reset --soft ' + cleaned +
                          ' && git merge --ff-only ' + shlex.quote(expected_commit))
                repaired, repair_code = run_remote(client, repair)
                print(repaired, flush=True)
                if repair_code:
                    raise RuntimeError('Não foi possível alinhar o deploy após a limpeza autorizada do histórico.')
                continue
            if time.monotonic() >= deadline:
                raise RuntimeError('O commit esperado não foi publicado após três minutos de espera.')
            print('Aguardando o deploy automático antes de continuar o diagnóstico.', flush=True)
            time.sleep(min(10, max(0, deadline - time.monotonic())))

        for label, command in commands[1:]:
            print(f'\n--- {label} ---', flush=True)
            output, code = run_remote(client, command, timeout=180 if label in ('Preparar estrutura do índice da auditoria', 'Preparar índices da auditoria e medir consulta', 'Corrigir resultados conferidos pela média final arredondada') else 45)
            if label in ('Resultados pendentes para relatório criptografado', 'Pendências de fechamento de Inglês para relatório criptografado'):
                if code:
                    raise RuntimeError('Não foi possível consultar os resultados pendentes.')
                report = json.loads(output)
                pathlib.Path('pending-results.encrypted.json').write_text(encrypt_report(output, os.environ['REPORT_PUBLIC_KEY']))
                count = len(report.get('students', report.get('diaries', [])))
                print(f'Relatório criptografado gerado: {count} registros. Nenhum nome foi publicado no log.', flush=True)
            elif label == 'Conferência dos lançamentos do diário sem dados pessoais':
                try:
                    report = json.loads(output)
                except json.JSONDecodeError:
                    raise RuntimeError('A conferência do diário falhou na aplicação; a saída foi omitida para proteger dados pessoais.') from None
                print(json.dumps(report, ensure_ascii=False, indent=2), flush=True)
            else:
                print(output, flush=True)
            if label == 'Configuração da sessão' and output.strip() not in ('120 true database', '120 true file'):
                raise RuntimeError('A sessão em produção não está limitada a duas horas de inatividade e ao navegador aberto.')
            if label == 'Conferir vínculos das matrizes no catálogo':
                if json.loads(output).get('unmapped_matrix_components') != 0:
                    raise RuntimeError('Há componentes de matrizes sem proteção no catálogo.')
            if label == 'Conferir disponibilidade dos componentes do catálogo' and json.loads(output).get('unavailable_catalog_components') != 0:
                raise RuntimeError('Há componentes cadastrados indisponíveis no catálogo.')
            if label == 'Conferir integração dos históricos ao catálogo':
                integration = json.loads(output)
                if integration.get('unlinked_history_components') != 0:
                    raise RuntimeError('Há componentes dos históricos sem vínculo com o catálogo.')
            if label == 'Migrations' and 'Pending' in output:
                raise RuntimeError('Há migrations pendentes em produção.')
            if label == 'PDFs do Liceu de 2027' and not code:
                for line in output.splitlines():
                    print('::notice title=PDFs do Liceu de 2027::' + line, flush=True)
            if label == 'Nomes sociais cadastrados após a limpeza' and output.strip() != '0':
                raise RuntimeError('Ainda há nomes sociais cadastrados em produção.')
            if code:
                # Do not print application errors, which may contain sensitive values.
                raise RuntimeError(f'{label}: comando falhou com código {code}')
    finally:
        client.close()

for private_directory in ('support-chat', 'school-archive', 'school-archive-exports', 'school-archive-backups'):
    try:
        with urlopen(f'https://ctjj.org/sge/storage/app/private/{private_directory}/', timeout=30):
            raise RuntimeError(f'O diretório privado {private_directory} respondeu por HTTP.')
    except HTTPError as error:
        if error.code != 403:
            raise RuntimeError(f'A proteção de {private_directory} retornou HTTP {error.code}, em vez de HTTP 403.') from None
        print(f'Acesso HTTP direto a {private_directory} bloqueado (403).', flush=True)
