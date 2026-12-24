<?php

use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Support\QuoteLink;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/QuoteFixtures.php';

/*
 * Ayudas de las pruebas de la página del cliente (0.92.0). Todas llevan el prefijo `sqp`. La página se abre como en un navegador de
 * verdad: sin sesión, con el enlace que recibió la persona.
 */

/** Un celular de los de siempre: las pruebas de Laravel no dicen qué navegador son, y un pedido sin decirlo es de un robot. */
const SQP_PHONE = 'Mozilla/5.0 (Linux; Android 13; SM-A135M) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36';

/** La dirección de la cotización, sin el dominio. */
function sqpPath($test, SalesQuote $quote, string $more = ''): string
{
    return bookingIn($test->ws, fn () => '/p/'.BookingSettings::publicKey($test->ws).'/cotizacion/'.QuoteLink::token($quote)).$more;
}

function sqpOpen($test, SalesQuote $quote, string $more = ''): TestResponse
{
    return $test->withHeader('User-Agent', SQP_PHONE)->get(sqpPath($test, $quote, $more));
}

function sqpPost($test, SalesQuote $quote, string $what, array $data = []): TestResponse
{
    return $test->withHeader('User-Agent', SQP_PHONE)->post(sqpPath($test, $quote, '/'.$what), $data);
}

/** El sello de la página abierta, con el reloj unos segundos después: nadie llena el formulario al instante. */
function sqpStamp($test, SalesQuote $quote): string
{
    preg_match('/name="_t" value="([^"]+)"/', (string) sqpOpen($test, $quote)->getContent(), $m);
    $test->travel(12)->seconds();

    return $m[1] ?? '';
}

/** Aceptarla como lo hace la persona: abre la página, escribe su nombre y toca el botón. */
function sqpSign($test, SalesQuote $quote, array $more = []): TestResponse
{
    $stamp = sqpStamp($test, $quote);

    return sqpPost($test, $quote, 'aceptar', $more + ['_t' => $stamp, 'v' => sqtNow($test, $quote)->version, 'nombre' => 'Ana María Restrepo']);
}

/** Una firma hecha con el dedo, con trazos de verdad. */
function sqpSignature(bool $blank = false): string
{
    $image = imagecreatetruecolor(320, 120);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
    if (! $blank) {
        imagesetthickness($image, 4);
        $ink = (int) imagecolorallocate($image, 15, 23, 42);
        imageline($image, 20, 90, 120, 20, $ink);
        imageline($image, 120, 20, 200, 100, $ink);
    }
    ob_start();
    imagepng($image);

    return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
}

/** El texto que se lee, sin etiquetas ni saltos. */
function sqpText(TestResponse $page): string
{
    $html = preg_replace('#<(style|script|noscript|template)\b.*?</\1>#s', ' ', (string) $page->getContent()) ?? '';

    return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES)) ?? '');
}
