<?php

use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Paper\QuotePaper;
use App\Domain\SalesQuotes\QuoteAcceptance;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\Workspaces\Support\BrandLogo;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/QuotePanelFixtures.php';

/*
 * La cotización en papel y la vista previa del equipo (0.92.0, docs/diseno/venta-en-el-chat.md §2.2 y §2.3): la misma cuenta de la página, sin nada que
 * no sea de esa cotización, y mirarla no la cambia ni la abre.
 */

beforeEach(fn () => sqtSetup($this));

/** Lo que dice el papel, en texto corrido. */
function sqpPaper($test, SalesQuote $quote): string
{
    $html = sqpIn($test, fn () => QuotePaper::html($test->ws->refresh(), sqtNow($test, $quote)));
    $text = html_entity_decode(strip_tags((string) preg_replace(['~<style>.*?</style>~s', '~<title>.*?</title>~s', '~<(?=[/a-z])~'], ['', '', ' <'], $html)));

    return trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{A0}", ' ', $text)));
}

function sqpPublic($test, SalesQuote $quote, string $tail = '/pdf'): TestResponse
{
    return $test->get('/p/'.BookingSettings::publicKey($test->ws).'/cotizacion/'.QuoteLink::token($quote).$tail);
}

it('lleva la marca, el número, lo que incluye, lo opcional aparte, la cuenta y las condiciones, y dice que no es una factura', function () {
    $this->ws->forceFill(['settings' => ['business_profile' => ['name' => 'Pinturas La 14', 'address' => 'Calle 14 # 8-20, Cali', 'contact' => 'hola@pinturasla14.co']] + (array) $this->ws->settings])->save();
    $quote = sqtSent($this, ['taxes' => 'added', 'tax_rate' => '19', 'lines' => [
        ['name' => 'Pintar fachada', 'detail' => "Dos manos.\nCon materiales", 'quantity' => '12.5', 'unit' => 'm²', 'price' => '40000', 'discount_type' => 'percent', 'discount' => '10'],
        ['name' => 'Transporte', 'quantity' => '1', 'price' => '80000', 'tax_rate' => '0'],
        ['name' => 'Revisión', 'quantity' => '1', 'price' => '0'],
        ['name' => 'Resane de paredes', 'quantity' => '1', 'price' => '300000', 'optional' => true, 'chosen' => false],
    ]]);
    $paper = sqpPaper($this, $quote);
    expect($paper)->toContain('Pinturas La 14', 'Calle 14 # 8-20, Cali', 'Cotización 1', 'Vale hasta el', 'Pintar la casa', 'Para Ana', '12,5 m²', 'Descuento de 10 %: $50.000 menos', 'Sin impuesto', 'Sin costo',
        'Puedes agregar', 'Resane de paredes', 'Subtotal $530.000', 'Impuestos (19 %) $85.500', 'Total $615.500', 'Te ahorras $50.000', 'Anticipo para empezar $307.750', 'Lo que queda después $307.750',
        'El anticipo aparta la fecha.', 'Es una cotización, no una factura.')
        // Quien tenga el papel no ve los datos de la persona.
        ->not->toContain((string) $this->ana->email)->not->toContain((string) $this->ana->phone)->not->toContain('Borrador');
    expect(sqtNow($this, $quote)->total)->toBe('615500.00');

    $pdf = sqpCall($this, 'GET', $quote->publicId().'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'inline; filename="cotizacion-1.pdf"');
    expect($pdf->getContent())->toStartWith('%PDF')->and($pdf->headers->get('Cache-Control'))->toContain('no-store');
});

it('la de una aceptada lleva solo lo que eligió, con su nombre, la firma, la fecha y el código de su página', function () {
    $quote = sqtSent($this);
    $ink = imagecreatetruecolor(300, 100);
    imagesavealpha($ink, true);
    imagefill($ink, 0, 0, (int) imagecolorallocatealpha($ink, 0, 0, 0, 127));
    imagesetthickness($ink, 5);
    imageline($ink, 20, 80, 270, 20, (int) imagecolorallocate($ink, 17, 24, 39));
    ob_start();
    imagepng($ink);
    $drawn = 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    sqtDo($this, fn (QuoteDesk $d) => $d->accept(sqtNow($this, $quote), QuoteAcceptance::contact(1, [], 'Ana Ruiz', $drawn)));
    $now = sqtNow($this, $quote);
    $paper = sqpPaper($this, $quote);
    expect($paper)->toContain('Aceptada', 'Cómo quedó aceptada', 'Ana Ruiz', strtoupper(implode(' ', str_split(substr((string) $now->accepted_hash, 0, 16), 4))), 'Total $1.200.000')
        ->not->toContain('Resane de paredes')->not->toContain('Vale hasta')->not->toContain('certificad');
    expect(sqpIn($this, fn () => QuotePaper::html($this->ws, $now)))->toContain('alt="Firma"');
    expect(sqpCall($this, 'GET', $quote->publicId().'/pdf')->assertOk()->getContent())->toStartWith('%PDF');
});

it('si se le pidió un código, el papel y el panel dicen por dónde lo confirmó', function () {
    $quote = sqtSent($this, ['verify' => true]);
    sqtDo($this, fn (QuoteDesk $d) => $d->accept(sqtNow($this, $quote), QuoteAcceptance::contact(1, [], 'Ana Ruiz', verified: 'email')));
    expect(sqpPaper($this, $quote))->toContain('Comprobación Confirmó que es su correo');
    sqpCall($this, 'GET', $quote->publicId())->assertOk()->assertJsonPath('quote.accepted', ['by' => 'contact', 'name' => 'Ana Ruiz', 'signed' => true, 'verified' => 'email']);

    // Sin código no se dice nada: nadie comprobó nada.
    $plain = sqtSent($this);
    sqtDo($this, fn (QuoteDesk $d) => $d->accept(sqtNow($this, $plain), QuoteAcceptance::contact(1, [], 'Ana Ruiz')));
    expect(sqpPaper($this, $plain))->toContain('Cómo quedó aceptada')->not->toContain('Comprobación');
});

it('el cliente la baja con su enlace; un borrador, una retirada o la de otro negocio lo devuelven a la página', function () {
    $quote = sqtSent($this);
    $this->app['auth']->forgetGuards();
    sqpPublic($this, $quote)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Referrer-Policy', 'no-referrer');
    // Bajarla no cuenta como abrirla ni la cambia.
    expect(sqtNow($this, $quote)->views)->toBe(0)->and(sqtNow($this, $quote)->status)->toBe('sent');

    $page = fn (SalesQuote $q): string => '/p/'.BookingSettings::publicKey($this->ws).'/cotizacion/'.QuoteLink::token($q);
    $draft = sqtDraft($this);
    expect(sqpPublic($this, $draft)->assertStatus(303)->headers->get('Location'))->toEndWith($page($draft));
    sqtDo($this, fn (QuoteDesk $d) => $d->cancel(sqtNow($this, $quote), $this->owner->id));
    sqpPublic($this, $quote)->assertStatus(303);
    $other = $this->workspaceFor($this->owner, 'Otro negocio');
    $this->get('/p/'.BookingSettings::publicKey($other).'/cotizacion/'.QuoteLink::token(sqtSent($this)).'/pdf')->assertStatus(303);
    $this->get('/p/'.BookingSettings::publicKey($this->ws).'/cotizacion/'.str_repeat('A', 64).'/pdf')->assertStatus(303);
});

it('bajarla muchas veces seguidas tiene un tope', function () {
    $quote = sqtSent($this);
    for ($i = 0; $i < 10; $i++) {
        sqpPublic($this, $quote)->assertOk();
    }
    sqpPublic($this, $quote)->assertStatus(429)->assertHeader('Retry-After', '60');
});

it('cincuenta renglones largos caben en varias hojas, y un renglón sin precio lo dice', function () {
    $line = fn (int $i): array => ['name' => 'Renglón '.$i, 'detail' => $i % 5 === 0 ? str_repeat('Un detalle largo con lo que lleva. ', 20) : null, 'quantity' => (string) $i, 'unit' => 'unidades', 'price' => $i === 50 ? null : '125000.50'];
    $quote = sqtDraft($this, ['lines' => array_map($line, range(1, 50))]);
    $paper = sqpPaper($this, $quote);
    expect($paper)->toContain('Borrador', 'Renglón 1 ', 'Renglón 50', 'Por definir', 'Pintar la casa');
    $pdf = sqpCall($this, 'GET', $quote->publicId().'/pdf')->assertOk()->assertHeader('Content-Disposition', 'inline; filename="cotizacion-pintar-la-casa.pdf"')->getContent();
    expect(preg_match_all('~/Type\s*/Page\b(?!s)~', (string) $pdf))->toBeGreaterThan(2);
});

it('un logo que no se ve sobre papel blanco no sale: va el nombre', function () {
    $logo = function (int $r, int $g, int $b): string {
        $img = imagecreatetruecolor(200, 60);
        imagefill($img, 0, 0, (int) imagecolorallocate($img, $r, $g, $b));
        ob_start();
        imagepng($img);

        return BrandLogo::store($this->ws->id, (string) ob_get_clean());
    };
    $quote = sqtSent($this);
    $this->ws->forceFill(['brand_kit' => ['logo' => $logo(20, 80, 160), 'color' => '#1450A0']])->save();
    expect(sqpIn($this, fn () => QuotePaper::html($this->ws, $quote)))->toContain('class="logo"');
    $this->ws->forceFill(['brand_kit' => ['logo' => $logo(255, 255, 255)]])->save();
    expect(sqpIn($this, fn () => QuotePaper::html($this->ws, $quote)))->not->toContain('class="logo"')->toContain('class="business"');
});

it('muestra cómo la va a ver el cliente con lo que todavía no se guarda, sin guardarlo', function () {
    $quote = sqtSent($this);
    $seen = fn (array $body) => sqpCall($this, 'POST', $quote->publicId().'/preview', $body);
    expect($seen([])->assertOk()->json('html'))->toContain('Pintar fachada e interiores')->toContain('1.200.000');
    expect($seen(sqpForm(['lines' => [['name' => 'Pintar solo la fachada', 'quantity' => '1', 'price' => '700000']]]))->assertOk()->json('html'))
        ->toContain('Pintar solo la fachada')->toContain('700.000')->not->toContain('1.200.000');
    // Nada cambió: ni el contenido, ni la versión, ni la historia, ni cuenta como abierta.
    $now = sqtNow($this, $quote);
    expect([$now->total, $now->version, $now->revision, $now->views, $now->items[0]->name])->toBe([$quote->total, 1, $quote->revision, 0, 'Pintar fachada e interiores'])
        ->and(sqtHistory($quote))->toBe(['created', 'sent']);
    $seen(['lines' => [['name' => '', 'quantity' => '1']]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.name');

    sqtDo($this, fn (QuoteDesk $d) => $d->accept(sqtNow($this, $quote), QuoteAcceptance::staff($this->owner->id)));
    expect($seen(sqpForm())->assertUnprocessable()->json('reason'))->toBe('locked')->and($seen([])->assertOk()->json('html'))->toContain('Pintar la casa');
    sqpCall($this, 'POST', $quote->publicId().'/preview', [], sqpAgent($this))->assertNotFound();
    sqpCall($this, 'GET', $quote->publicId().'/pdf', as: sqpAgent($this))->assertNotFound();
});
