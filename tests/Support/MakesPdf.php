<?php

namespace Tests\Support;

use Illuminate\Http\UploadedFile;

/**
 * Writes small one-page PDFs for tests: pieces of text, each at its place on the page.
 */
trait MakesPdf
{
    /**
     * @param  list<array{0: float|int, 1: float|int, 2: string}>  $texts  x, y and the text, in the order they are written
     * @return string the file's bytes
     */
    protected function pdfBytes(array $texts): string
    {
        $stream = '';
        foreach ($texts as [$x, $y, $text]) {
            $stream .= sprintf("BT /F1 10 Tf 1 0 0 1 %s %s Tm (%s) Tj ET\n", $x, $y, str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text));
        }
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
            '<< /Length '.strlen($stream)." >>\nstream\n".$stream.'endstream',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $number => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($number + 1)." 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer'."\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }

    /** An upload of the given bytes under the given name. */
    protected function upload(string $bytes, string $name, string $type = 'application/pdf'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'qm-test-');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, $type, null, true);
    }
}
