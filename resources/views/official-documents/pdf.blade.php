<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <style>
        @page { size: A4 {{ $officialDocument->orientation }}; margin: {{ $contentTopMargin ?? 150 }}px 24px 80px; }
        body { font-family: 'Atkinson Hyperlegible Next', DejaVu Sans, sans-serif; color: #2f241f; font-size: 12pt; line-height: {{ number_format((float) $officialDocument->line_spacing, 2, '.', '') }}; }
        @include('reports.partials.letterhead-styles')
        .letterhead-repeat { top: -{{ ($contentTopMargin ?? 150) - 16 }}px; }
        .document-footer { bottom: -68px !important; padding-top: 3px; }
        .document-footer-layout .document-footer-qr { height: 56px; }
        .document-footer-qr img { width: 56px; height: 56px; }
        .document-footer-layout .document-footer-qr,
        .document-footer-layout .document-footer-balance { width: 14%; }
        .document-footer-layout .document-footer-text { width: 72%; }
        @foreach($footerFontSizes ?? [] as $line => $size)
            .{{ $line }} { font-size: {{ $size }}pt; }
        @endforeach
        .official-content { margin-top: 0; }
        .official-content h2 { font-size: 16px; color: #44693D; margin: 14px 0 8px; }
        .official-content h3 { font-size: 14px; color: #44693D; margin: 12px 0 7px; }
        .official-content h4 { font-size: 13px; color: #44693D; margin: 10px 0 6px; }
        .official-content p, .official-content div { margin: 0 0 9px; }
        .official-content img { max-width: 100%; height: auto; }
        .official-content ul, .official-content ol { margin: 0 0 10px 20px; padding: 0; }
        .official-content li { margin-bottom: 4px; }
        .official-content blockquote { border-left: 3px solid #e6ddd8; margin: 10px 0; padding: 4px 0 4px 10px; color: #5f5a55; }
        .official-content a { color: #175d91; text-decoration: underline; }
        .official-content hr { border: 0; border-top: 1px solid #aaa; margin: 12px 0; }
        .official-content table { table-layout: fixed; width: 100%; border-collapse: collapse; margin: 10px 0; }
        .official-content tr { page-break-inside: avoid; }
        .official-content th, .official-content td { word-wrap: break-word; border: 1px solid #e6ddd8; padding: 6px; vertical-align: top; }
        .official-content th { background: #f6f0ea; }
    </style>
</head>
<body>
    @include('reports.partials.letterhead', [
        'title' => $officialDocument->title,
        'letterhead' => $letterhead,
        'issuedDocument' => $issuedDocument,
        'verificationUrl' => $verificationUrl,
    ])

    @unless($measureLayout ?? false)
        <main class="official-content">
            {!! $officialDocument->content_html !!}
        </main>
        @if($issuedDocument->payload['append_blank_page'] ?? false)
            <div class="blank-final-page" style="page-break-before: always; height: 1px;"></div>
        @endif
    @endunless

    @include('reports.partials.document-footer', ['showPageNumbers' => !($measureLayout ?? false)])
</body>
</html>
