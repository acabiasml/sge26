<?php

use App\Models\OfficialDocument;
use App\Support\OfficialDocumentPdf;
use App\Support\PdfMetadata;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// Manutenção pontual via console, sem expor conteúdo da ata ou código de autenticação no log.
if (PHP_SAPI !== 'cli' || ! app()->runningInConsole()) {
    exit(1);
}

app()->setLocale('pt_BR');
if (app()->isProduction()) {
    app('url')->forceRootUrl('https://ctjj.org/sge');
    app('url')->forceScheme('https');
}
DB::transaction(static function (): void {
    $document = OfficialDocument::query()->lockForUpdate()->findOrFail(25);
    $issued = $document->issuedDocument()->lockForUpdate()->firstOrFail();
    $title = Str::lower(Str::ascii($document->title));
    if (! str_contains($title, 'conselho de classe') || ! str_contains($title, 'bimestre')
        || $issued->type !== 'official-document' || $issued->issued_at?->toDateString() !== '2026-10-20'
        || $issued->file_path !== 'issued-documents/'.$issued->uuid.'.pdf') {
        throw new RuntimeException('A ata não corresponde à emissão autorizada.');
    }
    if ($issued->revoked_at || $issued->file_sha256 || $issued->signatureVersions()->exists() || $issued->registration()->exists()) {
        throw new RuntimeException('Emissão protegida ou revogada.');
    }
    $disk = Storage::disk('local');
    $path = $issued->file_path;
    $previous = $disk->get($path);
    if (! str_starts_with($previous ?? '', '%PDF-') || str_contains($previous, '/ByteRange')) {
        throw new RuntimeException('Arquivo ausente, inválido ou assinado.');
    }

    $issued->payload = array_replace($issued->payload ?? [], ['append_blank_page' => true]);
    $document->setRelation('issuedDocument', $issued);
    $pdf = app(OfficialDocumentPdf::class)->forDocument($document);
    $lines = $headers = $blankPages = $content = [];
    $pdf->getDomPDF()->setCallbacks([['event' => 'end_frame', 'f' => static function ($frame, $canvas) use (&$lines, &$headers, &$blankPages, &$content): void {
        $node = $frame->get_node();
        $page = $canvas->get_page_number();
        if ($node instanceof DOMElement) {
            if ($node->tagName === 'header') $headers[$page] = true;
            if ($node->tagName === 'main') $content[$page] = true;
            if ($node->getAttribute('class') === 'blank-final-page') $blankPages[] = $page;
        }
        if ($node->nodeType !== XML_TEXT_NODE || ! ($node->parentNode instanceof DOMElement)
            || ! str_starts_with($node->parentNode->getAttribute('class'), 'document-footer-')
            || trim($node->nodeValue) === '') {
            return;
        }
        $box = $frame->get_border_box();
        if ($box['x'] < 80 || $box['x'] + $box['w'] > $canvas->get_width() - 85) {
            throw new RuntimeException('Texto fora da coluna central.');
        }
        $lines[$canvas->get_page_number()][] = $box['y'];
    }]]);
    $bytes = PdfMetadata::stream($pdf, 'ata.pdf', $document->title.' - Beabá')->getContent();
    $pages = preg_match_all('~/Type\s*/Page\b~', $bytes);
    if (! str_starts_with($bytes, '%PDF-') || $pages < 4 || count($lines) !== $pages) {
        throw new RuntimeException('PDF incompleto.');
    }
    if (count($headers) !== $pages || $blankPages !== [$pages] || isset($content[$pages])
        || ! in_array($pages, [5, 6], true) || ! isset($content[$pages - 1])) {
        throw new RuntimeException('A página timbrada deve ser a última e acrescentar exatamente uma página.');
    }
    foreach ($lines as $rows) {
        if (count(array_unique($rows)) !== 3) {
            throw new RuntimeException('Rodapé com número incorreto de linhas.');
        }
    }

    // A troca por rename no mesmo diretório mantém a leitura atômica durante a reemissão.
    $tmp = $path.'.'.Str::uuid().'.tmp';
    try {
        $issued->saveOrFail();
        if (! $disk->put($tmp, $bytes, 'private') || $disk->get($tmp) !== $bytes
            || $disk->get($path) !== $previous || ! $disk->move($tmp, $path) || $disk->get($path) !== $bytes) {
            throw new RuntimeException('Falha na substituição ou na leitura do arquivo.');
        }
    } finally {
        $disk->delete($tmp);
    }
    echo "Ata atualizada e relida. Páginas: $pages. Última página timbrada sem conteúdo. Cabeçalhos e rodapés de três linhas verificados, paginação livre. Sem assinatura ou registro protegido.\n";
});
