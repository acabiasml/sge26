<?php

namespace App\Support;

final class SchoolArchiveCatalog
{
    public const GROUPS = [
        'institutional' => 'Arquivo institucional',
        'student' => 'Prontuários de estudantes',
        'staff' => 'Pastas funcionais',
        'governance' => 'Consulta institucional',
    ];

    public const CHECKLIST_STATUSES = ['present' => 'Presente', 'pending' => 'Pendente', 'not_applicable' => 'Não aplicável'];

    public const REVIEW_STATUSES = ['pending' => 'Aguardando conferência', 'approved' => 'Conferido', 'needs_review' => 'Inconsistência'];

    public const EVENT_LABELS = [
        'dashboard_viewed' => 'Consulta ao painel', 'index_viewed' => 'Consulta ao acervo',
        'diaries_viewed' => 'Consulta aos diários sem PDF', 'folders_viewed' => 'Consulta à lista de pastas',
        'folder_viewed' => 'Consulta à pasta', 'community_viewed' => 'Consulta institucional', 'document_viewed' => 'Consulta ao registro',
        'checklist_updated' => 'Atualização de checklist', 'version_added' => 'Versão arquivada', 'downloaded' => 'Download',
        'reviewed' => 'Conferência', 'withdrawn' => 'Retirada de uso', 'retention_updated' => 'Revisão da guarda',
        'annual_exported' => 'Exportação anual',
    ];

    public const SOURCES = [
        'portaria' => ['Portaria SEDUC-MT nº 486/2018', 'https://www.iomat.mt.gov.br/portal/edicoes/download/15256'],
        'education' => ['RN CEE-MT nº 009/2023', 'https://www.iomat.mt.gov.br/portal/edicoes/download/17304'],
        'issuance' => ['RN CEE-MT nº 018/2025', 'https://www.iomat.mt.gov.br/portal/edicoes/download/18265'],
        'lgpd' => ['Lei nº 13.709/2018 (LGPD)', 'https://legis.senado.leg.br/norma/27457334'],
    ];

    public const TYPES = [
        'legislation' => ['institutional', 'Legislação educacional', ['portaria' => 'art. 5º, VI, j']],
        'correspondence' => ['institutional', 'Correspondências expedidas e recebidas', ['portaria' => 'art. 5º, VI, k e q']],
        'calendar' => ['institutional', 'Calendários escolares', ['portaria' => 'arts. 5º, VI, l, e 9º, III']],
        'matrix' => ['institutional', 'Matrizes curriculares', ['portaria' => 'arts. 5º, VI, l, e 9º, II']],
        'authorization' => ['institutional', 'Criação, credenciamento e autorização de cursos', ['portaria' => 'arts. 5º, VI, m, e 9º, I', 'education' => 'art. 73']],
        'diary' => ['institutional', 'Diários de classe', ['portaria' => 'art. 5º, VI, n', 'education' => 'art. 72, parágrafo único']],
        'census-initial' => ['institutional', 'Censo Escolar · matrícula inicial', ['portaria' => 'arts. 5º, VI, r, e 10, parágrafo único']],
        'census-status' => ['institutional', 'Censo Escolar · Situação do Aluno', ['portaria' => 'arts. 5º, VI, r, e 10, parágrafo único']],
        'student-registration' => ['student', 'Identificação e cadastro', ['portaria' => 'arts. 5º, IV, h–j, e 14', 'education' => 'art. 80']],
        'student-enrollment' => ['student', 'Requerimento de matrícula', ['portaria' => 'art. 5º, IV, a', 'education' => 'arts. 74–80']],
        'student-renewal' => ['student', 'Requerimento de rematrícula', ['education' => 'art. 82']],
        'student-identity' => ['student', 'Documentos pessoais e comprovante de endereço', ['portaria' => 'art. 5º, IV, h, i e k', 'education' => 'art. 80']],
        'student-health' => ['student', 'Vacinação e outros comprovantes de saúde', ['portaria' => 'art. 5º, IV, j e m', 'education' => 'art. 80', 'lgpd' => 'arts. 5º, II, 11 e 46']],
        'student-previous' => ['student', 'Escolaridade anterior', ['portaria' => 'art. 5º, IV, f', 'education' => 'art. 80']],
        'student-record' => ['student', 'Ficha individual por ano ou fase', ['portaria' => 'art. 5º, IV, d']],
        'student-process' => ['student', 'Processos especiais e avaliações', ['portaria' => 'art. 5º, IV, c']],
        'student-follow-up' => ['student', 'Acompanhamento individual', ['portaria' => 'art. 5º, IV, e']],
        'student-portfolio' => ['student', 'Portfólio', ['portaria' => 'art. 5º, IV, b']],
        'student-statements' => ['student', 'Atestados escolares e outros documentos', ['portaria' => 'art. 5º, IV, l']],
        'student-contract' => ['student', 'Contrato educacional', ['portaria' => 'art. 5º, IV, n']],
        'student-completion' => ['student', 'Histórico e documentos de conclusão', ['portaria' => 'art. 5º, IV, f e g', 'issuance' => 'arts. 1º–9º']],
        'staff-registration' => ['staff', 'Identificação e cadastro funcional', ['portaria' => 'arts. 10–14']],
        'staff-education' => ['staff', 'Escolaridade e diplomas', ['portaria' => 'arts. 5º, V, a, e 14, XIV']],
        'staff-training' => ['staff', 'Formação continuada', ['portaria' => 'art. 5º, V, b']],
        'staff-identity' => ['staff', 'Documentos pessoais', ['portaria' => 'art. 5º, V, c']],
        'staff-contract' => ['staff', 'Contrato de trabalho e aditivos', ['portaria' => 'art. 5º, V, e']],
        'staff-health' => ['staff', 'Atestados médicos', ['portaria' => 'art. 5º, V, d', 'lgpd' => 'arts. 5º, II, 11 e 46']],
        'staff-other' => ['staff', 'Outros documentos funcionais', ['portaria' => 'arts. 5º, V, e, e 7º']],
        'regiment' => ['governance', 'Regimento Escolar', ['portaria' => 'art. 5º, VII', 'education' => 'art. 77']],
        'pedagogical-project' => ['governance', 'Projeto Político-Pedagógico', ['portaria' => 'art. 5º, VII']],
    ];

    public const PERSONAL_GROUPS = ['student', 'staff'];

    public const ANNUAL_CHECKLIST_TYPES = ['student-enrollment', 'student-renewal', 'student-record', 'student-contract'];

    public const RESTRICTED_TYPES = ['student-health', 'staff-health'];

    public const COMMUNITARY_TYPES = ['regiment', 'pedagogical-project', 'authorization', 'calendar', 'matrix'];

    public const BOOK_ALINEAS = [
        'visit' => 'a', 'transfer' => 'b', 'final-results' => 'c', 'special-process' => 'd',
        'high-school' => 'e', 'diploma' => 'f', 'delivery' => 'g', 'administrative' => 'h', 'pedagogical' => 'i',
        'disposal' => 'o', 'inventory' => 'p', 'correspondence' => 'q',
    ];

    public static function typesFor(string $group): array
    {
        return array_filter(self::TYPES, fn (array $type) => $type[0] === $group);
    }
}
