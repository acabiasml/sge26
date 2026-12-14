<?php

namespace App\Support;

use App\Models\OfficialDocument;
use Barryvdh\DomPDF\Facade\Pdf;

class OfficialDocumentPdf
{
    public function forDocument(OfficialDocument $document): \Barryvdh\DomPDF\PDF
    {
        $issued = $document->issuedDocument;
        $document->loadMissing('school');
        $letterhead = PdfLetterhead::make($document->school);
        if ($document->letterheadScope() === OfficialDocument::LETTERHEAD_MAINTAINER) {
            $letterhead = array_replace(PdfLetterhead::make(), ['footer_lines' => $letterhead['footer_lines']]);
        }

        return $this->make([
            'officialDocument' => $document,
            'issuedDocument' => $issued,
            'verificationUrl' => route('documents.verify', $issued->verification_code),
            'letterhead' => $letterhead,
        ]);
    }

    public function make(array $data): \Barryvdh\DomPDF\PDF
    {
        // Dompdf frame dimensions are points; CSS page margins here use pixels.
        $probe = Pdf::loadView('official-documents.pdf', array_merge($data, ['measureLayout' => true]))
            ->setPaper('a4', $data['officialDocument']->orientation);
        $header = 0;
        $footerFontSizes = [];
        $probe->getDomPDF()->setCallbacks([[
            'event' => 'end_frame',
            'f' => static function ($frame) use (&$header, &$footerFontSizes): void {
                $node = $frame->get_node();
                if (! $node instanceof \DOMElement) {
                    return;
                }
                if ($node->tagName === 'header') {
                    $header = $frame->get_border_box()['h'];
                }
                // Keep each footer line on one row, inside the space between the QR and page number.
                $class = $node->getAttribute('class');
                if ($node->tagName === 'div' && str_starts_with($class, 'document-footer-')) {
                    $width = $frame->get_content_box()['w'];
                    $textWidth = $frame->get_current_line_box()->w;
                    if ($textWidth > $width) {
                        $footerFontSizes[$class] = floor($frame->get_style()->font_size * ($width - 2) / $textWidth * 100) / 100;
                    }
                }
            },
        ]]);
        $probe->render();

        return Pdf::loadView('official-documents.pdf', array_merge($data, [
            // The footer uses 8 extra pixels. Keep the same body height and a 12px gap below the header.
            'contentTopMargin' => max(142, (int) ceil($header * 96 / 72) + 16 + 12),
            'footerFontSizes' => $footerFontSizes,
        ]))->setPaper('a4', $data['officialDocument']->orientation);
    }
}
