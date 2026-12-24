<?php

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\SalesQuotes\Models\SalesQuoteEvent;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\DeclineReasons;
use App\Domain\SalesQuotes\Support\QuoteContent;
use App\Domain\Services\Leads\Close\LostReasons;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/QuotePageFixtures.php';

/*
 * Aceptar, preguntar, decir que no y pedir que la actualicen desde la página del cliente (0.92.0, docs/diseno/venta-en-el-chat.md §2.3).
 * Lo que se guarda es lo que la persona tenía en la pantalla.
 */

beforeEach(fn () => sqtSetup($this));

/** Los renglones opcionales de una cotización, como los manda la página. */
function sqpOption($test, $quote): string
{
    return sqtNow($test, $quote)->items->firstWhere('optional', true)->publicId();
}

it('la acepta con su nombre: queda lo que vio, con su huella, y la página lo dice', function () {
    $quote = sqtSent($this);

    sqpSign($this, $quote)->assertStatus(303)->assertRedirect(sqpPath($this, $quote, '?listo=si'));
    $now = sqtNow($this, $quote);
    expect($now->status)->toBe('accepted')->and($now->accepted_by)->toBe('contact')->and($now->accepted_name)->toBe('Ana María Restrepo')
        ->and($now->accepted_version)->toBe($quote->version)->and($now->signature_kind)->toBe('typed')->and($now->signature)->toBeNull()
        ->and($now->total)->toBe('1200000.00')->and($now->accepted_hash)->toMatch('/^[a-f0-9]{64}$/')
        ->and(sqtEvents($this))->toContain('quote.accepted');

    expect(sqpText(sqpOpen($this, $quote, '?listo=si')))->toContain('¡Listo, la aceptaste!');
    $text = sqpText(sqpOpen($this, $quote));
    expect($text)->toContain('Ana María Restrepo la aceptó el lunes 4 de enero')->toContain('Cómo quedó aceptada')->toContain('Firmó escribiendo su nombre')
        ->toContain(strtoupper(implode(' ', str_split(substr((string) $now->accepted_hash, 0, 16), 4))))
        ->not->toContain('Tu nombre y apellido')->and(mb_strtolower($text))->not->toContain('certificad');
});

it('con un opcional marcado queda aceptado ese total, y el anticipo cambia con él', function () {
    $quote = sqtSent($this);

    sqpSign($this, $quote, ['con' => [sqpOption($this, $quote), 'sqi_01AAAAAAAAAAAAAAAAAAAAAAAA', ['x']]])->assertRedirect(sqpPath($this, $quote, '?listo=si'));
    $now = sqtNow($this, $quote);
    expect($now->total)->toBe('1500000.00')->and($now->deposit)->toBe('750000.00')
        ->and(sqpText(sqpOpen($this, $quote)))->toContain('Resane de paredes')->toContain('$1.500.000')->toContain('$750.000');
});

it('la firma con el dedo queda cifrada y se ve en la página', function () {
    $quote = sqtSent($this);
    $signature = sqpSignature();

    sqpSign($this, $quote, ['modo' => 'dedo', 'firma' => $signature])->assertRedirect(sqpPath($this, $quote, '?listo=si'));
    $now = sqtNow($this, $quote);
    $raw = (string) DB::table('sales_quotes')->where('id', $quote->id)->value('signature');
    expect($now->signature_kind)->toBe('drawn')->and($now->signature)->toBe($signature)->and($raw)->not->toBe('')->not->toContain('base64,')
        ->and((string) sqpOpen($this, $quote)->getContent())->toContain('alt="Firma de Ana María Restrepo"')->toContain($signature);
});

it('una firma en blanco, que no es una imagen o demasiado grande no la acepta, y lo que escribió sigue ahí', function (string $what) {
    $quote = sqtSent($this);
    $signature = match ($what) {
        'en blanco' => sqpSignature(blank: true),
        'vacía' => '',
        'otra cosa' => 'data:image/svg+xml;base64,'.base64_encode('<svg onload="alert(1)"/>'),
        'dañada' => 'data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\nnada"),
        default => 'data:image/png;base64,'.str_repeat('A', 200_100),
    };

    $page = sqpSign($this, $quote, ['modo' => 'dedo', 'firma' => $signature])->assertStatus(422);
    expect(sqpText($page))->toContain('Falta tu firma')->and((string) $page->getContent())->toContain('value="Ana María Restrepo"')->toContain('data-mode="dedo"')
        ->and(sqtNow($this, $quote)->status)->toBe('sent');
})->with(['en blanco', 'vacía', 'otra cosa', 'dañada', 'enorme']);

it('sin un nombre no se acepta; uno larguísimo o con código se guarda sin dañar nada', function () {
    $quote = sqtSent($this);
    foreach (['', '   ', '...', '12345', ['x']] as $name) {
        expect(sqpText(sqpSign($this, $quote, ['nombre' => $name])->assertStatus(422)))->toContain('Escribe tu nombre y tu apellido.');
    }
    expect(sqtNow($this, $quote)->status)->toBe('sent');

    sqpSign($this, $quote, ['nombre' => '<b>'.str_repeat('Añó', 400)])->assertRedirect(sqpPath($this, $quote, '?listo=si'));
    expect(mb_strlen((string) sqtNow($this, $quote)->accepted_name))->toBe(120)
        ->and((string) sqpOpen($this, $quote)->assertOk()->getContent())->not->toContain('<b>Añ');
});

it('si cambió mientras la leía no queda aceptada: ve lo que cambió y decide otra vez', function () {
    $quote = sqtSent($this);
    $stamp = sqpStamp($this, $quote);
    $seen = sqtNow($this, $quote)->version;
    sqtChange($this, $quote, ['lines' => [['name' => 'Pintar fachada e interiores', 'quantity' => '1', 'price' => '1350000']]]);

    $page = sqpPost($this, $quote, 'aceptar', ['_t' => $stamp, 'v' => $seen, 'nombre' => 'Ana Ruiz'])->assertStatus(409);
    $text = sqpText($page);
    expect($text)->toContain('Cambió mientras la leías')->toContain('$1.200.000')->toContain('$1.350.000')->toContain('Todavía no queda aceptada')
        ->and((string) $page->getContent())->toContain('value="Ana Ruiz"')->toContain('name="v" value="2"')
        ->and(sqtNow($this, $quote)->status)->toBe('sent')->and(sqtHistory($quote))->not->toContain('accepted');

    sqpPost($this, $quote, 'aceptar', ['_t' => $stamp, 'v' => 2, 'nombre' => 'Ana Ruiz'])->assertRedirect(sqpPath($this, $quote, '?listo=si'));
    expect(sqtNow($this, $quote)->total)->toBe('1350000.00')->and(sqtNow($this, $quote)->accepted_version)->toBe(2);
});

it('dos toques o dos personas la aceptan una vez, y la segunda ve quién fue', function () {
    $quote = sqtSent($this);
    $stamp = sqpStamp($this, $quote);
    $send = fn (string $name) => sqpPost($this, $quote, 'aceptar', ['_t' => $stamp, 'v' => 1, 'nombre' => $name]);

    $send('Ana Ruiz')->assertRedirect(sqpPath($this, $quote, '?listo=si'));
    $send('Ana Ruiz')->assertRedirect(sqpPath($this, $quote, '?listo=si'));
    $send('Pedro Gómez')->assertRedirect(sqpPath($this, $quote, '?listo=ya'));

    expect(sqtNow($this, $quote)->accepted_name)->toBe('Ana Ruiz')->and(array_count_values(sqtHistory($quote))['accepted'])->toBe(1)
        ->and(sqpText(sqpOpen($this, $quote, '?listo=ya')))->toContain('Esta cotización ya estaba aceptada')->toContain('Ana Ruiz la aceptó el');
});

it('vencida, retirada o ya pasada de fecha después de decir que no: no se acepta', function () {
    $expired = sqtSent($this);
    $declined = sqtSent($this);
    $cancelled = sqtSent($this);
    sqtDo($this, fn (QuoteDesk $d) => $d->decline($declined, 'contact', 'price'));
    $stamps = array_map(fn ($q) => sqpStamp($this, $q), [$expired, $declined, $cancelled]);
    sqtDo($this, fn (QuoteDesk $d) => $d->cancel($cancelled, $this->owner->id));
    $this->travel(20)->days();

    foreach ([$expired, $declined, $cancelled] as $i => $quote) {
        sqpPost($this, $quote, 'aceptar', ['_t' => $stamps[$i], 'v' => 1, 'nombre' => 'Ana Ruiz'])->assertRedirect(sqpPath($this, $quote));
        expect(sqtNow($this, $quote)->accepted_at)->toBeNull();
    }
    expect(sqpText(sqpOpen($this, $expired)))->toContain('venció el martes 19 de enero')->toContain('Pedir que la actualicen')->not->toContain('Tu nombre y apellido')
        ->and(sqpText(sqpOpen($this, $declined)))->toContain('venció el martes 19 de enero');
});

it('un robot no la acepta: ni el que llena todo, ni el que contesta al instante', function () {
    $quote = sqtSent($this);
    $stamp = sqpStamp($this, $quote);
    sqpPost($this, $quote, 'aceptar', ['_t' => $stamp, 'v' => 1, 'nombre' => 'Ana Ruiz', 'website' => 'https://x.test'])->assertRedirect(sqpPath($this, $quote));

    preg_match('/name="_t" value="([^"]+)"/', (string) sqpOpen($this, $quote)->getContent(), $m);
    $page = sqpPost($this, $quote, 'aceptar', ['_t' => $m[1], 'v' => 1, 'nombre' => 'Ana Ruiz'])->assertStatus(422);
    expect((string) $page->getContent())->toContain('value="Ana Ruiz"')->and(sqtNow($this, $quote)->status)->toBe('sent');

    // Dejarla abierta toda la tarde, o que el sello no llegue, no es de un robot.
    sqpPost($this, $quote, 'aceptar', ['v' => 1, 'nombre' => 'Ana Ruiz'])->assertRedirect(sqpPath($this, $quote, '?listo=si'));
});

it('si todo es opcional y no marca nada, le pide marcar algo', function () {
    $quote = sqtSent($this, ['lines' => [
        ['name' => 'Plan básico', 'quantity' => '1', 'price' => '100000', 'optional' => true, 'chosen' => true],
        ['name' => 'Plan completo', 'quantity' => '1', 'price' => '200000', 'optional' => true, 'chosen' => false],
    ]]);

    expect(sqpText(sqpOpen($this, $quote)))->toContain('Elige lo que quieras')->not->toContain('Qué incluye');
    expect(sqpText(sqpSign($this, $quote)->assertStatus(422)))->toContain('Marca al menos una de las opciones');
    sqpSign($this, $quote, ['con' => [sqtNow($this, $quote)->items->last()->publicId()]])->assertRedirect();
    expect(sqtNow($this, $quote)->total)->toBe('200000.00');
});

it('«No por ahora» guarda el motivo si lo dice, y todavía puede cambiar de idea', function () {
    $quote = sqtSent($this);
    // Las claves de fábrica de la lista del embudo (§4), sin «no volvió a contestar»: al perder el lead ya viene marcado el que dijo.
    expect(array_keys(DeclineReasons::all()))->toBe(['price', 'competitor', 'timing', 'not_offered', 'too_far', 'other']);
    $reason = array_key_first(DeclineReasons::all());
    expect(sqpText(sqpOpen($this, $quote)))->toContain('No por ahora')->toContain(DeclineReasons::all()[$reason]);

    sqpPost($this, $quote, 'ahora-no', ['motivo' => $reason])->assertRedirect(sqpPath($this, $quote, '?listo=no'));
    $now = sqtNow($this, $quote);
    expect($now->status)->toBe('declined')->and($now->decline_reason)->toBe($reason)
        ->and(sqpText(sqpOpen($this, $quote, '?listo=no')))->toContain('Gracias por contarnos')->toContain('la puedes aceptar hasta el martes 19 de enero')
        ->and(sqpText(sqpOpen($this, $quote)))->toContain('Nos dijiste que por ahora no');

    sqpSign($this, $quote)->assertRedirect(sqpPath($this, $quote, '?listo=si'));
    expect(sqtNow($this, $quote)->status)->toBe('accepted')->and(sqtNow($this, $quote)->decline_reason)->toBeNull();

    // Un motivo que no está en la lista no se guarda, y una aceptada no se rechaza desde un formulario viejo.
    $other = sqtSent($this);
    sqpPost($this, $other, 'ahora-no', ['motivo' => 'lo_que_sea'])->assertRedirect();
    sqpPost($this, $quote, 'ahora-no')->assertRedirect();
    expect(sqtNow($this, $other)->decline_reason)->toBeNull()->and(sqtNow($this, $quote)->status)->toBe('accepted');
});

it('en «No por ahora» salen los motivos que el negocio tiene en su lista, dichos por el cliente, y no los que escribió para sí', function () {
    sqtDo($this, fn () => LostReasons::for($this->ws->id)->with([['key' => 'price', 'label' => 'Se fue por precio'], ['key' => 'timing', 'label' => 'Más adelante'], ['label' => 'Regateó demasiado']], [])->switched(true)->save($this->ws->id));
    $quote = sqtSent($this);
    expect(sqpText(sqpOpen($this, $quote)))->toContain('Es más de lo que quiero gastar')->toContain('Ahora no es el momento')->toContain('Otro motivo')
        ->not->toContain('Me queda lejos')->not->toContain('Regateó')->not->toContain('Se fue por precio');
    sqpPost($this, $quote, 'ahora-no', ['motivo' => 'too_far'])->assertRedirect();
    expect(sqtNow($this, $quote)->status)->toBe('declined')->and(sqtNow($this, $quote)->decline_reason)->toBeNull();
});

it('«Tengo una pregunta» abre el WhatsApp del chat con el número de la cotización ya escrito, y avisa una vez', function () {
    $chat = paidChat($this, $this->ana);
    $quote = sqtSent($this, [], null, ['chat' => $chat, 'via' => 'inbox']);

    $to = (string) sqpPost($this, $quote, 'pregunta')->assertStatus(303)->headers->get('Location');
    expect($to)->toStartWith('https://wa.me/573000000000?text=')->and(urldecode($to))->toContain('Hola, tengo una pregunta sobre la cotización 1:');
    sqpPost($this, $quote, 'pregunta')->assertStatus(303);
    expect(array_count_values(sqtHistory($quote))['asked'])->toBe(1);

    // Sin WhatsApp, la página dice cómo encontrar al negocio.
    $quote = sqtSent($this);
    bookingIn($this->ws, fn () => ChannelAccount::query()->update(['status' => 'revoked']));
    expect(sqpText(sqpOpen($this, $quote)))->toContain('Escríbele a')->not->toContain('Tengo una pregunta');
    sqpPost($this, $quote, 'pregunta')->assertRedirect(sqpPath($this, $quote));
});

it('vencida, pide que la actualicen una vez, y cuando la renuevan queda como estaba', function () {
    $quote = sqtSent($this);
    sqpPost($this, $quote, 'actualizar')->assertRedirect(); // todavía vale: no hay nada que pedir
    expect(sqtHistory($quote))->not->toContain('asked');
    $this->travel(20)->days();

    sqpPost($this, $quote, 'actualizar')->assertRedirect(sqpPath($this, $quote, '?listo=actualizar'));
    sqpPost($this, $quote, 'actualizar')->assertRedirect();
    $asked = SalesQuoteEvent::withoutWorkspaceScope()->where('quote_id', $quote->id)->where('kind', 'asked')->get();
    expect($asked)->toHaveCount(1)->and($asked[0]->data['what'])->toBe('renew')
        ->and(sqpText(sqpOpen($this, $quote)))->toContain('Ya le avisamos a')->not->toContain('Pedir que la actualicen');

    sqtDo($this, fn (QuoteDesk $d) => $d->renew(sqtNow($this, $quote), now()->addDays(10)->toDateString(), $this->owner->id));
    sqpSign($this, $quote)->assertRedirect(sqpPath($this, $quote, '?listo=si'));
});

it('lo aceptado queda como estaba aunque el producto cambie de nombre o de precio', function () {
    $quote = sqtSent($this);
    sqpSign($this, $quote)->assertRedirect();
    $now = sqtNow($this, $quote);
    $event = SalesQuoteEvent::withoutWorkspaceScope()->where('quote_id', $quote->id)->where('kind', 'accepted')->sole();
    $kept = $event->snapshot;

    expect(QuoteContent::hash($kept))->toBe($now->accepted_hash)->and($kept['total'])->toBe('1200000.00')->and($kept['terms'])->toBe('El anticipo aparta la fecha.');
});

it('con muchas peticiones seguidas pide esperar', function () {
    $quote = sqtSent($this);
    foreach (range(1, 12) as $_) {
        sqpPost($this, $quote, 'ahora-no');
    }
    sqpPost($this, $quote, 'ahora-no')->assertStatus(429)->assertHeader('Retry-After', '60');
});

it('en el formulario ningún recuadro se llama como un campo: así la firma con el dedo sí llega', function () {
    // `form.elements.firma` junta los `id` y los `name`: con un `fieldset id="firma"` guardar la firma no hacía nada.
    $dom = new DOMDocument;
    @$dom->loadHTML((string) sqpOpen($this, sqtSent($this))->getContent());
    $path = new DOMXPath($dom);
    $names = [];
    foreach ($path->query('//form[@id="f-aceptar"]//*[self::input or self::button or self::fieldset or self::select or self::textarea or self::output]') as $field) {
        foreach (array_unique([$field->getAttribute('id'), $field->getAttribute('name')]) as $name) {
            $names[] = $name;
        }
    }
    $repeated = array_keys(array_filter(array_count_values(array_filter($names)), fn (int $n): bool => $n > 1));
    expect($names)->toContain('firma')->and($repeated)->toBe(['modo']); // los dos «¿cómo firmas?»
});
