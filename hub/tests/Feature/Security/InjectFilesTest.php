<?php

use App\Domain\Intelligence\Ai\Agent\Support\ActionTemplate;
use App\Domain\Knowledge\Extractors\DocxExtractor;
use App\Domain\Knowledge\Extractors\PdfExtractor;
use App\Domain\Knowledge\Support\KnowledgeFailure;
use App\Domain\Onsite\Support\WidgetValidator;
use App\Support\Net\UnsafeUrl;

/*
 * Archivos y datos que entran desde afuera (0.67.0, seguridad E5, E7, E9 y E10): un Word con entidades no se expande,
 * un PDF de miles de páginas no ocupa el worker, el botón de un widget no lleva a otro sitio y un dato del chat no
 * cambia la ruta de una acción propia.
 * Prefijo de las ayudas: «ifl».
 */

function iflDocx(string $xml): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'ifldocx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $zip->addFromString('word/document.xml', $xml);
    $zip->close();

    return $path;
}

/** Un PDF de texto con estas páginas (cada una con una línea). */
function iflPdf(int $pages): string
{
    $count = $pages;
    $objects = ['<< /Type /Catalog /Pages 2 0 R >>', ''];
    $kids = [];
    for ($i = 0; $i < $count; $i++) {
        $ops = "BT /F1 12 Tf 72 720 Td (Pagina {$i} del catalogo de pinturas.) Tj ET";
        $pageId = count($objects) + 1;
        $kids[] = "{$pageId} 0 R";
        $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents '.($pageId + 1).' 0 R /Resources << /Font << /F1 '.(2 * $count + 3).' 0 R >> >> >>';
        $objects[] = '<< /Length '.strlen($ops)." >>\nstream\n{$ops}\nendstream";
    }
    $objects[1] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.$count.' >>';
    $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $i => $body) {
        $offsets[] = strlen($pdf);
        $pdf .= ($i + 1)." 0 obj\n{$body}\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
    foreach ($offsets as $o) {
        $pdf .= sprintf("%010d 00000 n \n", $o);
    }
    $pdf .= "trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    $path = (string) tempnam(sys_get_temp_dir(), 'iflpdf');
    file_put_contents($path, $pdf);

    return $path;
}

function iflReason(callable $fn): ?string
{
    try {
        $fn();
    } catch (KnowledgeFailure $e) {
        return $e->reason;
    }

    return null;
}

it('E5: un Word con DOCTYPE o entidades (billion laughs, XXE) no se lee y no se expande', function () {
    $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
    $laughs = '<?xml version="1.0"?><!DOCTYPE w:document [<!ENTITY a "aaaaaaaaaa">'
        .implode('', array_map(fn (int $i) => '<!ENTITY '.chr(98 + $i).' "'.str_repeat('&'.chr(97 + $i).';', 10).'">', range(0, 8)))
        ."]><w:document {$w}><w:body><w:p><w:r><w:t>&j;</w:t></w:r></w:p></w:body></w:document>";
    $xxe = '<?xml version="1.0"?><!DOCTYPE w:document [<!ENTITY x SYSTEM "file:///etc/passwd">]>'
        ."<w:document {$w}><w:body><w:p><w:r><w:t>&x;</w:t></w:r></w:p></w:body></w:document>";
    $utf16 = mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE x [<!ENTITY a "b">]><x>&a;</x>', 'UTF-16LE', 'UTF-8');

    foreach ([$laughs, $xxe, $utf16] as $xml) {
        $path = iflDocx($xml);
        $started = microtime(true);
        expect(iflReason(fn () => app(DocxExtractor::class)->extract($path)))->toBe('unreadable')
            ->and(microtime(true) - $started)->toBeLessThan(2.0);
        @unlink($path);
    }

    // Un Word normal se sigue leyendo.
    $path = iflDocx("<?xml version=\"1.0\" encoding=\"UTF-8\"?><w:document {$w}><w:body><w:p><w:r><w:t>Garantía de 12 meses.</w:t></w:r></w:p></w:body></w:document>");
    expect(app(DocxExtractor::class)->extract($path)->blocks[0]['text'] ?? null)->toBe('Garantía de 12 meses.');
    @unlink($path);
});

it('E7: un PDF con más páginas que el tope falla con «demasiado grande» antes de leerlo', function () {
    config(['igr-ai.knowledge.pdf_max_pages' => 5]);
    $big = iflPdf(6);
    $small = iflPdf(3);

    expect(PdfExtractor::declaredPages($big))->toBe(6)
        ->and(iflReason(fn () => app(PdfExtractor::class)->extract($big)))->toBe('too_large')
        ->and(iflReason(fn () => app(PdfExtractor::class)->extract($small)))->toBeNull();

    @unlink($big);
    @unlink($small);
});

it('E7: cuenta las páginas aunque la marca quede partida entre dos trozos del archivo', function () {
    $path = (string) tempnam(sys_get_temp_dir(), 'iflpdf');
    file_put_contents($path, str_repeat(' ', 1024 * 1024 - 6).'/Type /Page /Type /Pages /Type/Page>>');
    expect(PdfExtractor::declaredPages($path))->toBe(2);
    // Y una «/Page» al final de un trozo que sigue con «s» en el siguiente no es una página.
    file_put_contents($path, str_repeat(' ', 1024 * 1024 - 11).'/Type /Pages /Count 1 >> /Type /Page');
    expect(PdfExtractor::declaredPages($path))->toBe(1);
    @unlink($path);
});

it('E9: el botón de un widget solo lleva a https con un host o a una ruta del sitio', function () {
    foreach (['//evil.com', '/\\evil.com', '/\\/evil.com', 'https:///evil.com', 'https:\\\\evil.com', 'javascript:alert(1)', ' JavaScript:alert(1)',
        'http://tienda.co', "/\tevil.com", "/ofertas\n/x", 'https://evil.com\\@tienda.co', 'data:text/html,hola'] as $bad) {
        expect(WidgetValidator::ctaUrl($bad))->toBe('', $bad);
    }
    foreach (['https://tienda.co/tienda/', '/ofertas?utm_source=barra', '/', 'HTTPS://Tienda.co'] as $ok) {
        expect(WidgetValidator::ctaUrl($ok))->toBe($ok);
    }
});

it('E10: un valor «.» o «..» no arma la URL de una acción propia', function () {
    expect(fn () => ActionTemplate::url('https://erp.test/pedidos/{{id}}/estado', ['id' => '..']))->toThrow(UnsafeUrl::class)
        ->and(fn () => ActionTemplate::url('https://erp.test/pedidos/{{id}}', ['id' => ' . ']))->toThrow(UnsafeUrl::class)
        ->and(ActionTemplate::url('https://erp.test/pedidos/{{id}}', ['id' => '../admin']))->toBe('https://erp.test/pedidos/..%2Fadmin')
        ->and(ActionTemplate::url('https://erp.test/pedidos/{{id}}', ['id' => '10683']))->toBe('https://erp.test/pedidos/10683');
});
