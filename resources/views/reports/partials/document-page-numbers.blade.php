<script type="text/php">
    if (isset($pdf, $fontMetrics)) {
        $font = $fontMetrics->getFont('DejaVu Sans', 'normal');
        $label = 'Página {PAGE_NUM} de {PAGE_COUNT}';
        $size = 7.6;
        $pageTextWidth = $fontMetrics->getTextWidth(str_replace('{PAGE_NUM}', '99', str_replace('{PAGE_COUNT}', '99', $label)), $font, $size);
        $x = $pdf->get_width() - 18 - $pageTextWidth;
        $y = $pdf->get_height() - 32;
        $pdf->page_text($x, $y, $label, $font, $size, [0.37, 0.35, 0.33]);
    }
</script>
