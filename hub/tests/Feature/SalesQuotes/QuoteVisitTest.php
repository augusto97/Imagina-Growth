<?php

use App\Domain\SalesQuotes\Page\QuoteVisit;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Net\FormStamp;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

require_once __DIR__.'/QuotePageFixtures.php';

/*
 * «Abrirla» es que la abra el cliente (0.92.0, docs/diseno/venta-en-el-chat.md §2.4): ni la vista previa de WhatsApp, ni los programas que
 * revisan enlaces, ni alguien del equipo.
 */

beforeEach(function () {
    sqtSetup($this);
    $this->quote = sqtSent($this);
});

/** El aviso que manda la página abierta, `$after` segundos después de pintarse. */
function sqvTell($test, array $data = [], array $headers = [], int $after = 9): bool
{
    $stamp = FormStamp::issue('sales-quote:'.$test->quote->id);
    $test->travel($after)->seconds();
    $test->withHeaders($headers + ['User-Agent' => SQP_PHONE])->post(sqpPath($test, $test->quote, '/abierta'), $data + ['_t' => $stamp, 'como' => 'toque', 'celular' => '1', 'robot' => '0'])->assertNoContent();

    return sqtNow($test, $test->quote)->first_viewed_at !== null;
}

/** El panel abierto en ese navegador, con la sesión de esa persona. */
function sqvSession($test, User $user): void
{
    $id = Str::random(40);
    app('session')->driver()->getHandler()->write($id, json_encode([Auth::guard('web')->getName() => $user->id]));
    config(['session.serialization' => 'json']);
    $test->withCookie(config('session.cookie'), $id);
}

it('pedir la página no cuenta, la pida quien la pida', function (string $agent) {
    $this->withHeader('User-Agent', $agent)->get(sqpPath($this, $this->quote))->assertOk();
    expect(sqtNow($this, $this->quote)->first_viewed_at)->toBeNull()->and(sqtHistory($this->quote))->not->toContain('viewed');
})->with([
    'la vista previa de WhatsApp' => ['WhatsApp/2.24.20.89 A'],
    'la de Facebook y Messenger' => ['facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)'],
    'un antivirus con un navegador de verdad' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36'],
    'nada' => [''],
]);

it('cuenta cuando una persona la toca, mueve el ratón o usa el teclado, y en el celular cuando la lee', function (array $data, int $after, bool $counts) {
    expect(sqvTell($this, $data, after: $after))->toBe($counts);
})->with([
    'la toca' => [['como' => 'toque'], 3, true],
    'mueve el ratón' => [['como' => 'raton', 'celular' => '0'], 3, true],
    'usa el teclado' => [['como' => 'tecla', 'celular' => '0'], 3, true],
    'la lee en el celular sin tocarla' => [['como' => 'lectura'], 9, true],
    'la dejó abierta en un computador que nadie mira' => [['como' => 'lectura', 'celular' => '0'], 30, false],
    'pasó por ella dos segundos' => [['como' => 'lectura'], 2, false],
    'contesta en el mismo instante' => [['como' => 'toque'], 0, false],
    'no dice cómo' => [['como' => 'otra'], 9, false],
    'sin el sello de la página' => [['_t' => ''], 9, false],
    'un navegador que maneja un programa' => [['robot' => '1'], 9, false],
]);

it('no cuenta lo que no sale de la propia página, ni un programa que se presenta', function (array $headers) {
    expect(sqvTell($this, [], $headers))->toBeFalse();
})->with([
    'un navegador sin pantalla' => [['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/130.0.0.0 Safari/537.36']],
    'otro sitio' => [['Origin' => 'https://otro.test']],
    'otro sitio, según el navegador' => [['Sec-Fetch-Site' => 'cross-site']],
    'la carga antes de abrirla' => [['Sec-Purpose' => 'prefetch;prerender']],
]);

it('el sello de otra cotización no sirve', function () {
    expect(sqvTell($this, ['_t' => FormStamp::issue('sales-quote:'.sqtSent($this)->id)]))->toBeFalse();
});

it('alguien del equipo con el panel abierto en ese celular no cuenta, aunque use el enlace del cliente', function () {
    sqvSession($this, $this->owner);
    expect(sqvTell($this))->toBeFalse();
    $page = $this->withHeader('User-Agent', SQP_PHONE)->get(sqpPath($this, $this->quote))->assertOk();
    expect(sqpText($page))->toContain('Estás viendo lo que ve tu cliente')->and($page->getCookie('igr_equipo', false))->not->toBeNull();
});

it('quien tiene cuenta en otro negocio sí es un cliente', function () {
    $other = $this->userWith2fa();
    $this->workspaceFor($other, 'Otro negocio');
    sqvSession($this, $other);
    expect(sqpText(sqpOpen($this, $this->quote)))->not->toContain('Estás viendo lo que ve tu cliente')->and(sqvTell($this))->toBeTrue();
});

it('con «Recordarme» también se sabe que es del equipo, y con la clave vieja ya no', function () {
    $laura = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $laura->forceFill(['remember_token' => 'token-de-laura'])->save();
    $this->withCookie(Auth::guard('web')->getRecallerName(), $laura->id.'|token-de-laura|'.$laura->getAuthPassword());
    expect(sqvTell($this))->toBeFalse();

    $laura->forceFill(['remember_token' => 'otro'])->save();
    expect(sqvTell($this))->toBeTrue();
});

it('el enlace del equipo marca ese navegador, también en el dominio del negocio, y no se lo puede inventar nadie', function () {
    $url = bookingIn($this->ws, fn () => QuoteVisit::teamUrl($this->ws, $this->quote));
    $path = parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
    $answer = $this->withHeader('User-Agent', SQP_PHONE)->get($path)->assertRedirect(sqpPath($this, $this->quote)); // la dirección queda limpia
    $cookie = $answer->getCookie('igr_equipo', false);
    expect($cookie)->not->toBeNull()->and($cookie->isHttpOnly())->toBeTrue();

    $this->withUnencryptedCookie('igr_equipo', $cookie->getValue());
    expect(sqvTell($this))->toBeFalse();

    $this->withUnencryptedCookie('igr_equipo', 'inventada');
    $this->get(sqpPath($this, $this->quote, '?equipo='.(time() + 600).'.'.str_repeat('a', 32)))->assertOk(); // no redirige: no es de aquí
    expect(sqvTell($this))->toBeTrue();
});

it('el enlace del equipo se acaba, y el de otro negocio no sirve', function () {
    $path = fn ($ws, $quote) => bookingIn($ws, fn () => (string) parse_url(QuoteVisit::teamUrl($ws, $quote), PHP_URL_QUERY));
    $mine = $path($this->ws, $this->quote);
    $this->travel(11)->minutes();
    $this->withHeader('User-Agent', SQP_PHONE)->get(sqpPath($this, $this->quote, '?'.$mine))->assertOk();

    $other = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    $theirs = 'equipo='.explode('=', $path($other, $this->quote))[1];
    $this->withHeader('User-Agent', SQP_PHONE)->get(sqpPath($this, $this->quote, '?'.$theirs))->assertOk();
});

it('una aceptada la puede volver a mirar sin que avise nada', function () {
    sqpSign($this, $this->quote)->assertRedirect();
    expect(sqvTell($this))->toBeTrue()->and(sqtNotices('quote.viewed'))->toBe([]);
});

it('una retirada o un borrador no cuentan', function () {
    sqtDo($this, fn (QuoteDesk $d) => $d->cancel($this->quote, $this->owner->id));
    expect(sqvTell($this))->toBeFalse();
});
