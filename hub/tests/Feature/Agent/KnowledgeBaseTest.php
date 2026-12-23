<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Actions\ReviewAgentKnowledge;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\KnowledgeInventory;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Knowledge\Actions\RecordKnowledgeGap;
use App\Domain\Knowledge\Contracts\KnowledgeRetriever;
use App\Domain\Knowledge\Data\ExtractedText;
use App\Domain\Knowledge\Extractors\DocxExtractor;
use App\Domain\Knowledge\Extractors\HtmlExtractor;
use App\Domain\Knowledge\Extractors\PdfExtractor;
use App\Domain\Knowledge\Extractors\TextExtractor;
use App\Domain\Knowledge\Models\KnowledgeChunk;
use App\Domain\Knowledge\Models\KnowledgeGap;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\HybridRetriever;
use App\Domain\Knowledge\Support\KnowledgeChunker;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/*
 * Base de conocimiento del agente (0.5.0, modulos.md M11 «Lo que sabe», inteligencia.md §6.8).
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    Storage::fake('local');
});

/** Un PDF mínimo de verdad (una página, Helvetica) con estas líneas. */
function kbPdf(array $lines): string
{
    $ops = 'BT /F1 12 Tf 72 720 Td 14 TL';
    foreach ($lines as $line) {
        $ops .= ' ('.str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line).') Tj T*';
    }
    $ops .= ' ET';
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
        '<< /Length '.strlen($ops)." >>\nstream\n{$ops}\nendstream",
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
    ];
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

    return $pdf."trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
}

/** Un DOCX mínimo: título de estilo «Heading1», párrafos y una tabla. */
function kbDocx(): string
{
    $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
    $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?><w:document {$w}><w:body>"
        .'<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Garantías</w:t></w:r></w:p>'
        .'<w:p><w:r><w:t xml:space="preserve">La instalación tiene garantía de </w:t></w:r><w:r><w:t>12 meses.</w:t></w:r></w:p>'
        .'<w:tbl><w:tr><w:tc><w:p><w:r><w:t>Plan básico</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>$90.000</w:t></w:r></w:p></w:tc></w:tr></w:tbl>'
        .'</w:body></w:document>';
    $path = tempnam(sys_get_temp_dir(), 'kbdocx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $zip->addFromString('word/document.xml', $xml);
    $zip->close();
    $bytes = (string) file_get_contents($path);
    @unlink($path);

    return $bytes;
}

function kbSource($test, array $payload): array
{
    return $test->actingAs($test->owner)->post("{$test->api}/agent/knowledge/sources", $payload, ['Accept' => 'application/json'])->assertCreated()->json('source');
}

it('normaliza sin tildes ni mayúsculas y recorta los plurales igual en el texto y en la pregunta', function () {
    expect(KnowledgeText::normalize('¿Hacen ENVÍOS a Medellín?'))->toBe('hacen envio a medellin')
        ->and(KnowledgeText::normalize('envío'))->toBe(KnowledgeText::normalize('envíos'))
        ->and(KnowledgeText::normalize('color'))->toBe(KnowledgeText::normalize('colores'))
        ->and(KnowledgeText::normalize('luz'))->toBe(KnowledgeText::normalize('luces'))
        ->and(KnowledgeText::normalize('ciudad'))->toBe(KnowledgeText::normalize('ciudades'))
        ->and(KnowledgeText::normalize('mes'))->toBe(KnowledgeText::normalize('meses'))
        ->and(KnowledgeText::terms('Hola, ¿cuánto cuestan los envíos a Medellín?'))->toBe(['cuestan', 'envio', 'medellin'])
        ->and(KnowledgeText::booleanQuery(['cuestan', 'envio', 'a1', 'medellin']))->toBe('cuestan* envio* medellin*')
        ->and(KnowledgeText::terms('hola, buenas tardes'))->toBe([]);
});

it('parte en trozos por sección, corta lo largo y une un final muy corto', function () {
    $para = fn (int $n, string $w = 'palabra') => implode(' ', array_fill(0, $n, $w)).'.';
    $doc = new ExtractedText(null, [
        ['heading' => true, 'text' => 'Envíos'],
        ['heading' => false, 'text' => $para(200)], ['heading' => false, 'text' => $para(200)], ['heading' => false, 'text' => $para(200)],
        ['heading' => true, 'text' => 'Pagos'],
        ['heading' => false, 'text' => $para(10, 'nequi')],
        ['heading' => true, 'text' => 'Garantías'],
        ['heading' => false, 'text' => $para(300, 'garantia')], ['heading' => false, 'text' => $para(20, 'final')],
        ['heading' => true, 'text' => 'Largo'],
        ['heading' => false, 'text' => $para(1000, 'largo')],
    ]);
    $chunks = (new KnowledgeChunker)->chunk($doc, 'Mi documento');
    $by = collect($chunks)->groupBy('heading');

    expect($by['Envíos'])->toHaveCount(3)
        ->and($by['Pagos'])->toHaveCount(1)->and($by['Pagos'][0]['words'])->toBe(10)
        ->and($by['Garantías'])->toHaveCount(1)->and($by['Garantías'][0]['words'])->toBe(320)
        ->and(collect($chunks)->max('words'))->toBeLessThanOrEqual(380)
        ->and($by['Largo']->sum('words'))->toBe(1000);
    // Sin títulos, el de la fuente.
    expect((new KnowledgeChunker)->chunk(new ExtractedText(null, [['heading' => false, 'text' => 'Hola mundo']]), 'Mi documento')[0]['heading'])->toBe('Mi documento');
});

it('lee Markdown, Word, PDF y páginas web sin el menú ni el pie', function () {
    $md = (new TextExtractor)->extract("# Servicios\n\nLimpieza **profunda** desde \$80.000.\n- Incluye [agenda](https://x.co/a)\n\n## Horarios\nLunes a viernes");
    expect($md->blocks)->toBe([
        ['heading' => true, 'text' => 'Servicios'],
        ['heading' => false, 'text' => "Limpieza profunda desde \$80.000.\n• Incluye agenda (https://x.co/a)"],
        ['heading' => true, 'text' => 'Horarios'],
        ['heading' => false, 'text' => 'Lunes a viernes'],
    ]);
    // Un TXT guardado en Windows-1252 se lee igual.
    expect((new TextExtractor)->extract(mb_convert_encoding('Envíos a Medellín', 'Windows-1252', 'UTF-8'))->blocks[0]['text'])->toBe('Envíos a Medellín');

    $docxPath = tempnam(sys_get_temp_dir(), 'kb');
    file_put_contents($docxPath, kbDocx());
    $docx = (new DocxExtractor)->extract($docxPath);
    @unlink($docxPath);
    expect($docx->blocks)->toBe([
        ['heading' => true, 'text' => 'Garantías'],
        ['heading' => false, 'text' => 'La instalación tiene garantía de 12 meses.'],
        ['heading' => false, 'text' => 'Plan básico | $90.000'],
    ]);

    $pdfPath = tempnam(sys_get_temp_dir(), 'kb');
    file_put_contents($pdfPath, kbPdf(['ENVIOS', 'Hacemos envios a Medellin', 'en dos dias habiles.']));
    $pdf = (new PdfExtractor)->extract($pdfPath);
    @unlink($pdfPath);
    expect(collect($pdf->blocks)->pluck('text')->implode(' '))->toContain('Hacemos envios a Medellin')
        ->and(collect($pdf->blocks)->firstWhere('heading', true)['text'] ?? null)->toBe('Envios');

    $html = '<html><head><title>Servicios | Spa</title></head><body>'
        .'<header class="site-header"><nav><a href="/">Inicio</a><a href="/blog">Blog</a></nav></header>'
        .'<div class="cookie-banner">Usamos cookies</div>'
        .'<main><h1>Limpieza facial</h1><p>Desde <strong>$80.000</strong>, dura 60 minutos.</p><ul><li>Incluye hidratación</li></ul>'
        .'<div class="elementor-widget-text-editor"><p>Atendemos en la sede norte.</p></div><script>var x = 1;</script></main>'
        .'<footer>© 2026 Spa · Todos los derechos</footer></body></html>';
    $web = (new HtmlExtractor)->extract($html);
    $text = collect($web->blocks)->pluck('text')->implode(' | ');
    expect($web->title)->toBe('Servicios | Spa')
        ->and($text)->toBe('Limpieza facial | Desde $80.000, dura 60 minutos. | Incluye hidratación | Atendemos en la sede norte.');
});

it('las fuentes se leen en la cola, se pueden ver, cambiar, re-sincronizar y borrar sin dejar trozos', function () {
    Http::fake([
        'spa.co/servicios' => Http::response('', 301, ['Location' => '/servicios/']),
        'spa.co/servicios/' => Http::sequence()
            ->push('<html><body><main><h2>Masajes</h2><p>Masaje relajante de 60 minutos.</p></main><footer>Pie</footer></body></html>', 200, ['Content-Type' => 'text/html; charset=utf-8'])
            ->push('<html><body><main><h2>Masajes</h2><p>Masaje de piedras calientes.</p></main></body></html>', 200, ['Content-Type' => 'text/html']),
    ]);
    $faq = kbSource($this, ['kind' => 'faq', 'question' => '¿Tienen parqueadero?', 'body' => 'Sí, parqueadero gratis en la sede norte.']);
    $text = kbSource($this, ['kind' => 'text', 'title' => 'Políticas', 'body' => "# Cambios\nTienes 30 días para cambios con la factura."]);
    $pdf = kbSource($this, ['kind' => 'file', 'file' => UploadedFile::fake()->createWithContent('catalogo.pdf', kbPdf(['Hacemos envios a Medellin.']))]);
    $docx = kbSource($this, ['kind' => 'file', 'file' => UploadedFile::fake()->createWithContent('garantias.docx', kbDocx())]);
    $txt = kbSource($this, ['kind' => 'file', 'file' => UploadedFile::fake()->createWithContent('horarios.md', "## Horarios\nLunes a sábado de 8 a 6.")]);
    $web = kbSource($this, ['kind' => 'web', 'url' => 'https://spa.co/servicios']);

    $list = $this->actingAs($this->owner)->getJson("{$this->api}/agent/knowledge")->assertOk();
    expect(collect($list->json('sources'))->pluck('status')->unique()->all())->toBe(['ready'])
        ->and(collect($list->json('sources'))->firstWhere('id', $faq['id'])['title'])->toBe('¿Tienen parqueadero?')
        ->and(collect($list->json('sources'))->firstWhere('id', $pdf['id'])['title'])->toBe('catalogo')
        ->and(collect($list->json('sources'))->firstWhere('id', $web['id'])['chunks'])->toBe(1)
        ->and($list->json('usage.sources'))->toBe(6);
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/agent/knowledge/sources/{$web['id']}")->assertOk();
    expect($detail->json('chunks.0.heading'))->toBe('Masajes')->and($detail->json('chunks.0.text'))->toBe('Masaje relajante de 60 minutos.');
    $docxChunks = $this->actingAs($this->owner)->getJson("{$this->api}/agent/knowledge/sources/{$docx['id']}")->json('chunks');
    expect($docxChunks[0]['heading'])->toBe('Garantías')->and($docxChunks[0]['text'])->toContain('12 meses');
    $file = ($this->in)(fn () => KnowledgeSource::findByPublicId($pdf['id']))->file_path;
    Storage::disk('local')->assertExists($file);
    expect($file)->toStartWith('knowledge/'.$this->ws->id.'/');

    // Re-sincronizar la página la vuelve a leer y reemplaza sus trozos.
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/knowledge/sources/{$web['id']}/resync")->assertOk();
    $chunks = ($this->in)(fn () => KnowledgeChunk::query()->where('source_id', KnowledgeSource::findByPublicId($web['id'])->id)->pluck('text')->all());
    expect($chunks)->toBe(['Masaje de piedras calientes.']);

    // Cambiar el texto reemplaza (no suma) sus trozos.
    $this->actingAs($this->owner)->post("{$this->api}/agent/knowledge/sources/{$text['id']}", ['body' => 'Cambios en 15 días.'], ['Accept' => 'application/json'])->assertOk();
    $textChunks = ($this->in)(fn () => KnowledgeChunk::query()->where('source_id', KnowledgeSource::findByPublicId($text['id'])->id)->pluck('text')->all());
    expect($textChunks)->toBe(['Cambios en 15 días.']);

    // Borrar quita la fuente, sus trozos y el archivo.
    $this->actingAs($this->owner)->deleteJson("{$this->api}/agent/knowledge/sources/{$pdf['id']}")->assertOk();
    Storage::disk('local')->assertMissing($file);
    expect(($this->in)(fn () => KnowledgeChunk::query()->count()))->toBe(5);

    // Quien solo usa la bandeja puede ver, no cambiar.
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->getJson("{$this->api}/agent/knowledge")->assertOk()->assertJsonPath('can_manage', false);
    $this->actingAs($agent)->postJson("{$this->api}/agent/knowledge/sources", ['kind' => 'faq', 'question' => 'x', 'body' => 'y'])->assertForbidden();
    $this->actingAs($agent)->deleteJson("{$this->api}/agent/knowledge/sources/{$faq['id']}")->assertForbidden();
});

it('relee solas las páginas cada semana y deja en «Por revisar» lo que cambió de precio, sin gastar IA (0.78.0)', function () {
    $page = fn (string $body) => Http::response('<html><body><main><h2>Envíos</h2>'.$body.'</main></body></html>', 200, ['Content-Type' => 'text/html']);
    $web = ['<p>El domicilio en Bogotá cuesta $12.000 y llega en 2 días.</p><p>Somos una tienda familiar.</p>'];
    Http::fake(['spa.co/envios' => function () use (&$web, $page) {
        return $web[0] instanceof Closure ? ($web[0])() : $page($web[0]);
    }]);
    $source = kbSource($this, ['kind' => 'web', 'title' => 'Envíos', 'url' => 'https://spa.co/envios']);
    $faq = kbSource($this, ['kind' => 'faq', 'question' => '¿Cuánto vale el domicilio?', 'body' => 'Cuesta $12.000 en Bogotá.']);
    kbSource($this, ['kind' => 'faq', 'question' => '¿Atienden domingos?', 'body' => 'No, de lunes a sábado.']);
    ($this->in)(fn () => AgentSettings::current($this->ws->id)->forceFill(['enabled' => true, 'learning' => ['organize' => true]])->save());
    ($this->in)(fn () => Cache::forever(ReviewAgentKnowledge::fingerprintKey($this->ws->id), KnowledgeInventory::fingerprint($this->ws)));
    $ai = FakeAiGateway::install();
    $read = fn () => ($this->in)(fn () => KnowledgeSource::findByPublicId($source['id']));
    $chunk = fn () => ($this->in)(fn () => KnowledgeChunk::query()->where('source_id', $read()->id)->value('text'));
    $cards = fn () => $this->actingAs($this->owner)->getJson("{$this->api}/agent/proposals")->assertOk()->json('data');
    $web = ['<p>El domicilio en Bogotá cuesta $15.000 y llega en 2 días.</p><p>Somos una tienda familiar desde siempre.</p>'];

    // A los 3 días todavía no; a los 7, a las 9 de la mañana del negocio.
    $this->travelTo(now('America/Bogota')->addDays(3)->setTime(9, 27));
    $this->artisan('igr:knowledge:refresh-web')->assertSuccessful();
    $this->travelTo(now('America/Bogota')->addDays(5)->setTime(4, 27));
    $this->artisan('igr:knowledge:refresh-web')->assertSuccessful();
    expect($chunk())->toContain('$12.000');
    $this->travelTo(now('America/Bogota')->setTime(9, 27));
    $this->artisan('igr:knowledge:refresh-web')->assertSuccessful();

    expect($chunk())->toContain('$15.000')->not->toContain('$12.000')->and($read()->status)->toBe('ready')->and($cards())->toHaveCount(1);
    $card = $cards()[0];
    expect($card['kind'])->toBe('page')->and($card['title'])->toBe('Cambió tu página «Envíos»')->and($card['impact'])->toBe('high')
        // Solo el precio: que sean una tienda familiar «desde siempre» no le importa a un cliente.
        ->and($card['options'][0]['changes'])->toHaveCount(1)
        ->and($card['options'][0]['changes'][0]['before'])->toBe('El domicilio en Bogotá cuesta $12.000 y llega en 2 días.')
        ->and($card['options'][0]['changes'][0]['after'])->toBe('El domicilio en Bogotá cuesta $15.000 y llega en 2 días.')
        ->and(array_column($card['items'], 'ref'))->toBe([$faq['id']])
        ->and($ai->requests)->toBe([])
        // «Ordena lo que sabe» usa IA: que la página cambie sola no la dispara.
        ->and(($this->in)(fn () => ReviewAgentKnowledge::due($this->ws)))->toBeFalse();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/proposals/{$card['id']}/dismiss")->assertOk();
    expect($cards())->toBe([]);

    // Una caída o una página en mantenimiento no le borran lo que sabía, y se intenta al otro día.
    foreach ([[fn () => Http::response('', 503), 'http_error'], ['<p>Volvemos pronto.</p>', 'shrunk']] as [$answer, $error]) {
        $web = [$answer];
        $this->travelTo(now('America/Bogota')->addDays($error === 'shrunk' ? 1 : 7)->setTime(9, 27));
        $this->artisan('igr:knowledge:refresh-web')->assertSuccessful();
        expect($read()->error)->toBe($error)->and($chunk())->toContain('$15.000')->and($cards())->toBe([]);
    }
    $web = ['<p>El domicilio en Bogotá es gratis y llega en 2 días.</p><p>Somos una tienda familiar.</p>'];
    $this->travelTo(now('America/Bogota')->addDay()->setTime(9, 27));
    $this->artisan('igr:knowledge:refresh-web')->assertSuccessful();
    expect($read()->status)->toBe('ready')->and($read()->error)->toBeNull()->and($chunk())->toContain('gratis')->and($cards())->toHaveCount(1);

    // Con el agente apagado no se lee nada.
    ($this->in)(fn () => AgentSettings::current($this->ws->id)->forceFill(['enabled' => false])->save());
    $web = ['<p>El domicilio en Bogotá cuesta $20.000 y llega en 2 días.</p>'];
    $this->travelTo(now('America/Bogota')->addDays(8)->setTime(9, 27));
    $this->artisan('igr:knowledge:refresh-web')->assertSuccessful();
    expect($chunk())->toContain('gratis');
});

it('dice en palabras por qué una fuente no se pudo leer', function () {
    Http::fake(['spa.co/*' => Http::response('no existe', 404), 'otra.co/*' => Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf'])]);
    $web = kbSource($this, ['kind' => 'web', 'url' => 'https://spa.co/borrada']);
    $notHtml = kbSource($this, ['kind' => 'web', 'url' => 'https://otra.co/folleto']);
    $scan = kbSource($this, ['kind' => 'file', 'file' => UploadedFile::fake()->createWithContent('escaneado.pdf', kbPdf([]))]);
    $sources = collect($this->actingAs($this->owner)->getJson("{$this->api}/agent/knowledge")->json('sources'))->keyBy('id');

    expect($sources[$web['id']]['status'])->toBe('failed')->and($sources[$web['id']]['error'])->toBe('http_error')
        ->and($sources[$web['id']]['error_message'])->toContain('no respondió bien')
        ->and($sources[$notHtml['id']]['error'])->toBe('not_html')
        ->and($sources[$scan['id']]['error'])->toBe('pdf_no_text');
    // Un archivo que no es lo que dice su extensión ni se guarda.
    $this->actingAs($this->owner)->post("{$this->api}/agent/knowledge/sources", ['kind' => 'file', 'file' => UploadedFile::fake()->createWithContent('falso.pdf', 'hola')], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors(['file']);
    $this->actingAs($this->owner)->post("{$this->api}/agent/knowledge/sources", ['kind' => 'file', 'file' => UploadedFile::fake()->createWithContent('hoja.xlsx', 'x')], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors(['file']);
});

it('busca con o sin tildes y en plural o singular, solo en el espacio de trabajo propio', function () {
    kbSource($this, ['kind' => 'text', 'title' => 'Envíos', 'body' => "# Envíos\nHacemos envío a Medellín y Bogotá en 2 días hábiles. El domicilio cuesta \$12.000."]);
    kbSource($this, ['kind' => 'text', 'title' => 'Colores', 'body' => "# Colores\nTenemos la pintura en color azul, rojo y verde."]);
    kbSource($this, ['kind' => 'faq', 'question' => '¿Tienen parqueadero?', 'body' => 'Sí, gratis para clientes.']);
    $search = fn (string $q, $ws = null) => ($this->in)(fn () => app(KnowledgeRetriever::class)->search(($ws ?? $this->ws)->id, $q));

    // Desde la 0.7.0 la búsqueda es híbrida; sin el servicio de ML (como aquí) es exactamente la de palabras.
    expect(app(KnowledgeRetriever::class))->toBeInstanceOf(HybridRetriever::class)
        ->and($search('¿hacen envios a medellin?')[0]->sourceTitle)->toBe('Envíos')
        ->and($search('ENVÍO MEDELLÍN')[0]->text)->toContain('Medellín')
        ->and($search('qué colores tienen')[0]->sourceTitle)->toBe('Colores')
        ->and($search('parqueaderos')[0]->heading)->toBe('¿Tienen parqueadero?')
        ->and($search('hola buenas tardes'))->toBe([])
        ->and($search('mascotas'))->toBe([]);
    // Con varias palabras gana el trozo que tiene más de ellas.
    expect($search('pintura azul envío')[0]->sourceTitle)->toBe('Colores');

    $other = $this->workspaceFor($this->userWith2fa());
    expect(app(CurrentWorkspace::class)->run($other, fn () => app(KnowledgeRetriever::class)->search($other->id, 'envios medellin')))->toBe([]);
});

it('respeta los topes del plan: fuentes y palabras', function () {
    config(['igr-ai.knowledge.max_sources' => 1, 'igr-ai.knowledge.max_words' => 12]);
    kbSource($this, ['kind' => 'faq', 'question' => '¿Abren domingos?', 'body' => 'No, de lunes a sábado.']);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/knowledge/sources", ['kind' => 'faq', 'question' => '¿Hay parqueadero?', 'body' => 'Sí.'])
        ->assertUnprocessable()->assertJsonValidationErrors(['kind']);

    config(['igr-ai.knowledge.max_sources' => 5]);
    $big = kbSource($this, ['kind' => 'text', 'title' => 'Largo', 'body' => str_repeat('palabra ', 30)]);
    $source = collect($this->actingAs($this->owner)->getJson("{$this->api}/agent/knowledge")->json('sources'))->firstWhere('id', $big['id']);
    expect($source['status'])->toBe('failed')->and($source['error'])->toBe('word_limit')->and($source['error_message'])->toContain('tope de palabras');
});

it('la ficha tiene tope de palabras, absorbe las políticas de antes y guarda los temas', function () {
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'assist', 'max_steps' => 6,
        'policies' => ['shipping' => 'Envío gratis desde $150.000.', 'hours' => 'Lunes a viernes.'], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    $show = $this->actingAs($this->owner)->getJson("{$this->api}/agent/knowledge")->assertOk();
    expect($show->json('profile.sections.shipping'))->toBe('Envío gratis desde $150.000.')
        ->and($show->json('profile.sections.about'))->toBe('')->and($show->json('profile.max_words'))->toBe(3000);

    $sections = ['about' => 'Spa en Manizales con 10 años.', 'offer' => 'Limpieza facial desde $80.000 (60 minutos).', 'shipping' => 'Envío gratis desde $150.000.', 'hours' => 'Lunes a viernes.'];
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/knowledge/profile", ['scope' => 'el spa y sus tratamientos', 'profile' => $sections])
        ->assertOk()->assertJsonPath('profile.sections.offer', 'Limpieza facial desde $80.000 (60 minutos).')->assertJsonPath('profile.scope', 'el spa y sus tratamientos');
    $settings = ($this->in)(fn () => AgentSettings::current($this->ws->id));
    expect($settings->profileTexts())->toBe(['about' => 'Spa en Manizales con 10 años.', 'offer' => 'Limpieza facial desde $80.000 (60 minutos).', 'shipping' => 'Envío gratis desde $150.000.', 'hours' => 'Lunes a viernes.'])
        ->and($settings->policyTexts())->toBe(['shipping' => 'Envío gratis desde $150.000.', 'hours' => 'Lunes a viernes.'])
        ->and($settings->profileWords())->toBe(KnowledgeText::wordCount(implode("\n", $sections)));

    $this->actingAs($this->owner)->putJson("{$this->api}/agent/knowledge/profile", ['profile' => ['faq' => str_repeat('palabra ', 3001)]])
        ->assertUnprocessable()->assertJsonValidationErrors(['profile']);
    // La pantalla de antes que manda políticas las deja en la ficha sin borrar lo demás.
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", ['enabled' => true, 'default_mode' => 'assist', 'policies' => ['returns' => '30 días.'],
        'handoff_rules' => ['keywords' => ['asesor']], 'discount_rules' => ['enabled' => false], 'max_steps' => 5])->assertOk();
    expect(($this->in)(fn () => AgentSettings::current($this->ws->id))->profileTexts())->toHaveKeys(['about', 'offer', 'returns']);
    // El agente sin permiso de administrar no la cambia.
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->putJson("{$this->api}/agent/knowledge/profile", ['profile' => []])->assertForbidden();
});

it('importa páginas de la web conectada desde su sitemap', function () {
    [$site] = $this->connectedSite($this->ws, 'tienda.co');
    Http::fake([
        'tienda.co/wp-sitemap.xml' => Http::response('<?xml version="1.0"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .'<sitemap><loc>https://tienda.co/wp-sitemap-users-1.xml</loc></sitemap><sitemap><loc>https://tienda.co/wp-sitemap-posts-page-1.xml</loc></sitemap></sitemapindex>', 200, ['Content-Type' => 'application/xml']),
        'tienda.co/wp-sitemap-posts-page-1.xml' => Http::response('<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .'<url><loc>https://tienda.co/</loc></url><url><loc>https://tienda.co/preguntas-frecuentes/</loc></url><url><loc>https://otro.co/x/</loc></url>'
            .'<url><loc>https://tienda.co/wp-content/uploads/folleto.pdf</loc></url></urlset>', 200, ['Content-Type' => 'application/xml']),
        'tienda.co/preguntas-frecuentes/' => Http::response('<html><body><main><h2>Envíos</h2><p>Llegamos a todo el país.</p></main></body></html>', 200, ['Content-Type' => 'text/html']),
        'tienda.co/wp-sitemap-users-1.xml' => Http::response('nunca', 500),
        '*' => Http::response('', 404),
    ]);
    $pages = $this->actingAs($this->owner)->getJson("{$this->api}/agent/knowledge/web-pages")->assertOk();
    expect($pages->json('pages'))->toBe([
        ['url' => 'https://tienda.co/', 'title' => 'Inicio', 'imported' => false],
        ['url' => 'https://tienda.co/preguntas-frecuentes/', 'title' => 'Preguntas frecuentes', 'imported' => false],
    ]);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'users'));

    $import = $this->actingAs($this->owner)->postJson("{$this->api}/agent/knowledge/web-import", ['pages' => [['url' => 'https://tienda.co/preguntas-frecuentes/', 'title' => 'Preguntas frecuentes']]])->assertCreated();
    expect($import->json('sources.0.status'))->toBe('ready')->and($import->json('sources.0.chunks'))->toBe(1);
    expect($this->actingAs($this->owner)->getJson("{$this->api}/agent/knowledge/web-pages")->json('pages.1.imported'))->toBeTrue();
    // La misma página otra vez no se duplica.
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/knowledge/web-import", ['pages' => [['url' => 'https://tienda.co/preguntas-frecuentes']]])->assertCreated()->assertJsonPath('skipped', 1);
    expect(($this->in)(fn () => KnowledgeSource::query()->count()))->toBe(1);
});

describe('el agente con su base de conocimiento', function () {
    beforeEach(function () {
        $this->account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001']));
        $this->contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'phone' => '+573001234567']));
        $this->conversation = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->account->id,
            'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]));
        ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
            'profile' => ['about' => 'Spa en Manizales.', 'offer' => 'Limpieza facial desde $80.000, dura 60 minutos.'],
            'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
        $this->dispatcher = FakeMessageDispatcher::install();
        app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
        $this->turn = function (string $text): AgentTurn {
            $inbound = ($this->in)(fn () => Message::query()->create([
                'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'provider_message_id' => 'wamid.'.uniqid(), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
                'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $this->conversation->id,
            ]));
            ($this->in)(fn () => app(ConversationAgent::class)->onInbound($this->conversation->fresh(), $inbound));

            return ($this->in)(fn () => AgentTurn::query()->where('inbound_message_id', $inbound->id)->firstOrFail());
        };
    });

    it('la ficha va en el system, igual en cada turno; sin biblioteca no se ofrece la búsqueda', function () {
        $ai = FakeAiGateway::install()->reply('La limpieza facial cuesta desde $80.000 y dura 60 minutos.')->reply('Somos un spa en Manizales.');
        $first = ($this->turn)('¿Cuánto cuesta la limpieza facial?');
        ($this->turn)('¿Dónde quedan?');

        expect($first->status)->toBe('replied')->and($first->validation['ok'])->toBeTrue()
            ->and($ai->requests[0]['request']->system)->toContain('Limpieza facial desde $80.000')->toContain('Ficha del negocio')->not->toContain('search_knowledge')
            ->and($ai->requests[1]['request']->system)->toBe($ai->requests[0]['request']->system)
            ->and($ai->requests[0]['tools'])->not->toContain('search_knowledge')->not->toContain('get_policies');
    });

    it('busca en la biblioteca, responde con sus cifras y dice qué fuente usó', function () {
        $faq = kbSource($this, ['kind' => 'faq', 'question' => '¿Tienen parqueadero?', 'body' => 'Sí, parqueadero gratis en la sede norte; el masaje relajante cuesta $95.000.']);
        $ai = FakeAiGateway::install()->callTool('search_knowledge', ['query' => 'parqueadero'])
            ->reply('Sí, tenemos parqueadero gratis en la sede norte. El masaje relajante cuesta $95.000.');
        $turn = ($this->turn)('¿Tienen parqueadero?');

        expect($turn->status)->toBe('replied')->and($turn->validation['ok'])->toBeTrue()
            ->and($turn->validation['attempts'][0]['needs_lookup'])->toBeFalse()
            ->and($turn->validation['sources'])->toBe([['id' => $faq['id'], 'title' => '¿Tienen parqueadero?']])
            ->and($ai->requests[0]['tools'])->toContain('search_knowledge')
            ->and($ai->requests[0]['request']->system)->toContain('search_knowledge')
            ->and($this->dispatcher->dispatched[0]->context['text'])->toContain('$95.000');
        expect(($this->in)(fn () => KnowledgeGap::query()->count()))->toBe(0);
    });

    it('una cifra que no está en la ficha ni en lo que encontró no sale', function () {
        kbSource($this, ['kind' => 'faq', 'question' => '¿Tienen parqueadero?', 'body' => 'Sí, parqueadero gratis en la sede norte.']);
        FakeAiGateway::install()->callTool('search_knowledge', ['query' => 'masaje precio'])->reply('El masaje cuesta $120.000.')->reply('El masaje cuesta $120.000.')
            ->reply('El masaje cuesta $120.000.');
        $turn = ($this->turn)('¿Cuánto cuesta el masaje?');

        // 0.24.1: la corrección, y después una última vez sin la cifra.
        expect($turn->status)->toBe('handoff')->and($turn->handoff_reason)->toBe('unverified_numbers')
            ->and($turn->validation['attempts'])->toHaveCount(3)->and($turn->validation['attempts'][0]['unknown'])->toBe(['$120.000']);
    });

    it('si no encuentra, dice que no sabe y la pregunta queda sin responder (sin datos personales y sumando repetidas)', function () {
        kbSource($this, ['kind' => 'faq', 'question' => '¿Tienen parqueadero?', 'body' => 'Sí, gratis.']);
        $script = fn () => FakeAiGateway::install()->callTool('search_knowledge', ['query' => 'mascotas'])->callTool('search_knowledge', ['query' => 'perros gatos'])
            ->reply('No tengo ese dato. ¿Quieres que te comunique con una persona del equipo?');
        $script();
        $turn = ($this->turn)('¿Aceptan mascotas? mi cel es 300 123 4567');
        $script();
        ($this->turn)('¿Aceptan  MASCOTAS? mi cel es 300 123 4567');

        expect($turn->status)->toBe('replied')->and($turn->validation['sources'])->toBe([]);
        $gaps = ($this->in)(fn () => KnowledgeGap::query()->get());
        expect($gaps)->toHaveCount(1)->and($gaps[0]->times)->toBe(2)->and($gaps[0]->status)->toBe('open')
            ->and($gaps[0]->question)->toContain('[teléfono]')->not->toContain('4567')
            ->and((string) DB::table('knowledge_gaps')->value('question'))->not->toContain('mascotas');

        // «Probar el agente» no deja preguntas sin responder.
        FakeAiGateway::install()->callTool('search_knowledge', ['query' => 'wifi'])->reply('No tengo ese dato.');
        $sandbox = $this->actingAs($this->owner)->postJson("{$this->api}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => '¿Tienen wifi?']]])->assertOk();
        expect($sandbox->json('sources'))->toBe([])->and(($this->in)(fn () => KnowledgeGap::query()->count()))->toBe(1);

        // El dueño la responde: queda como pregunta y respuesta de la biblioteca.
        $list = $this->actingAs($this->owner)->getJson("{$this->api}/agent/knowledge/gaps")->assertOk();
        expect($list->json('data.0.times'))->toBe(2);
        $id = $list->json('data.0.id');
        $answered = $this->actingAs($this->owner)->postJson("{$this->api}/agent/knowledge/gaps/{$id}/answer", ['question' => '¿Aceptan mascotas?', 'answer' => 'Sí, mascotas pequeñas con correa.'])->assertOk();
        expect($answered->json('gap.status'))->toBe('answered')->and($answered->json('source.kind'))->toBe('faq')->and($answered->json('source.status'))->toBe('ready')
            ->and($answered->json('gap.source_id'))->toBe($answered->json('source.id'));
        expect(($this->in)(fn () => app(KnowledgeRetriever::class)->search($this->ws->id, 'mascotas'))[0]->text)->toBe('Sí, mascotas pequeñas con correa.');
        $this->actingAs($this->owner)->getJson("{$this->api}/agent/knowledge/gaps")->assertJsonCount(0, 'data');
        $this->actingAs($this->owner)->getJson("{$this->api}/agent/knowledge/gaps?status=answered")->assertJsonCount(1, 'data');
    });

    it('«Probar el agente» dice qué fuentes usó cada respuesta', function () {
        $faq = kbSource($this, ['kind' => 'faq', 'question' => '¿Hay wifi?', 'body' => 'Sí, wifi gratis.']);
        FakeAiGateway::install()->callTool('search_knowledge', ['query' => 'wifi'])->reply('Sí, hay wifi gratis.');
        $this->actingAs($this->owner)->postJson("{$this->api}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => '¿Tienen wifi?']]])
            ->assertOk()->assertJsonPath('sources', [['id' => $faq['id'], 'title' => '¿Hay wifi?']])->assertJsonPath('tool_calls.0.name', 'search_knowledge');
    });
});

it('descartar una pregunta y nada se cruza entre espacios de trabajo', function () {
    $gap = ($this->in)(fn () => app(RecordKnowledgeGap::class)->handle($this->ws->id, '¿Venden tarjetas de regalo?'));
    $source = kbSource($this, ['kind' => 'faq', 'question' => '¿Abren festivos?', 'body' => 'No.']);
    $other = $this->workspaceFor($this->userWith2fa());
    $otherOwner = $this->userWith2fa();
    $theirs = $this->workspaceFor($otherOwner);
    $api = "/api/w/{$theirs->publicId()}";

    // Con los IDs de este espacio de trabajo, desde otro: no existen.
    $this->actingAs($otherOwner)->getJson("{$api}/agent/knowledge/sources/{$source['id']}")->assertNotFound();
    $this->actingAs($otherOwner)->deleteJson("{$api}/agent/knowledge/sources/{$source['id']}")->assertNotFound();
    $this->actingAs($otherOwner)->postJson("{$api}/agent/knowledge/gaps/{$gap->publicId()}/dismiss")->assertNotFound();
    $this->actingAs($otherOwner)->getJson("{$api}/agent/knowledge")->assertOk()->assertJsonCount(0, 'sources')->assertJsonPath('gaps_open', 0);
    $this->actingAs($this->owner)->getJson("/api/w/{$other->publicId()}/agent/knowledge")->assertNotFound();

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/knowledge/gaps/{$gap->publicId()}/dismiss")->assertOk()->assertJsonPath('gap.status', 'dismissed');
    // Descartada no se vuelve a abrir, pero cuenta.
    ($this->in)(fn () => app(RecordKnowledgeGap::class)->handle($this->ws->id, '¿venden tarjetas de regalo?'));
    expect(($this->in)(fn () => KnowledgeGap::query()->first()))->status->toBe('dismissed')->times->toBe(2);
});
