<?php

use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\SecretText;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Models\SalesQuoteEvent;
use App\Domain\SalesQuotes\Page\AcceptCode;
use App\Domain\SalesQuotes\QuoteAcceptance;
use App\Domain\SalesQuotes\QuoteDesk;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/QuotePageFixtures.php';

/*
 * Comprobar que es ella antes de aceptar (0.92.0, docs/diseno/venta-en-el-chat.md §2.3): si el negocio lo pide, firmar manda un código al
 * WhatsApp o al correo que ya tiene la persona, y la cotización queda aceptada cuando lo escribe. Lo que firmó espera cifrado un rato, así
 * que puede salir a buscar el código y volver.
 */

beforeEach(function () {
    sqtSetup($this);
    bookingIn($this->ws, fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'email', 'provider' => 'smtp', 'display_name' => 'Correo', 'identity' => 'hola@pinturas.test', 'config' => [], 'status' => 'active', 'is_default' => true]));
});

/** Los códigos que salieron, del primero al último. @return list<string> */
function sqcCodes($test): array
{
    return array_values(array_filter(array_map(fn (OutboundMessage $m): ?string => $m->secret, $test->mailer->dispatched)));
}

/** Por dónde salió cada uno. @return list<string> */
function sqcVia($test): array
{
    return array_values(array_map(fn (OutboundMessage $m): string => $m->channel->value, array_filter($test->mailer->dispatched, fn (OutboundMessage $m): bool => $m->secret !== null)));
}

/** El paso al que lo mandó después de firmar. */
function sqcStep(TestResponse $signed): string
{
    parse_str((string) parse_url((string) $signed->assertStatus(303)->headers->get('Location'), PHP_URL_QUERY), $query);

    return (string) ($query['codigo'] ?? '');
}

function sqcType($test, SalesQuote $quote, string $step, string $code, array $more = []): TestResponse
{
    return sqpPost($test, $quote, 'codigo', $more + ['intento' => $step, 'codigo' => $code]);
}

/** Una que pide código, mandada por el chat de WhatsApp de Ana. */
function sqcQuote($test, array $more = [], bool $chat = true): SalesQuote
{
    return sqtSent($test, $more + ['verify' => true], null, $chat ? ['chat' => sqcChat($test), 'via' => 'inbox'] : []);
}

/** Los mensajes quedan en la base, como los deja el despachador. */
function sqcKeep($test): void
{
    $test->mailer->respondWith(fn (OutboundMessage $m) => DispatchResult::queued(Message::withoutWorkspaceScope()->create(['workspace_id' => $m->workspaceId, 'contact_id' => $m->contactId, 'channel' => $m->channel->value,
        'kind' => $m->kind->value, 'direction' => 'out', 'provider' => 'test', 'source_type' => $m->sourceType, 'source_id' => $m->sourceId, 'idempotency_key' => $m->idempotencyKey, 'status' => 'sent', 'payload' => [], 'queued_at' => now()])->id));
}

/** El chat de WhatsApp de Ana; siempre el mismo. */
function sqcChat($test): Conversation
{
    return $test->chat ??= paidChat($test, $test->ana);
}

it('firmar no la acepta: le llega un código por el mismo chat y, al escribirlo, queda aceptado justo lo que firmó', function () {
    $quote = sqcQuote($this);
    $extra = $quote->items->firstWhere('optional', true)->publicId();
    expect(sqpText(sqpOpen($this, $quote)))->toContain('Después te mandamos un código a tu WhatsApp ••• 4567');

    $step = sqcStep(sqpSign($this, $quote, ['con' => [$extra], 'modo' => 'dedo', 'firma' => sqpSignature()]));
    $message = $this->mailer->dispatched[0];
    expect(sqtNow($this, $quote)->status)->toBe('sent')->and(sqtHistory($quote))->not->toContain('accepted')
        ->and($message->channel->value)->toBe('whatsapp')->and($message->secret)->toMatch('/^\d{6}$/')->and($message->context['text'])->toContain(SecretText::MASK)->toContain('cotización 1')->not->toContain($message->secret);

    // Salió a buscar el código y el navegador volvió a cargar la página: ahí sigue, con lo que marcó y sin sus datos.
    $page = sqpOpen($this, $quote, '?codigo='.$step)->assertOk();
    expect(sqpText($page))->toContain('Falta el código')->toContain('••• 4567')->toContain('$1.500.000')->not->toContain('Ana María Restrepo')->not->toContain($message->secret);

    $done = sqcType($this, $quote, $step, substr($message->secret, 0, 3).' '.substr($message->secret, 3))->assertStatus(303);
    $now = sqtNow($this, $quote);
    expect($done->headers->get('Location'))->toEndWith('?listo=si')->and($now->only(['status', 'accepted_by', 'accepted_name', 'signature_kind', 'total']))
        ->toBe(['status' => 'accepted', 'accepted_by' => 'contact', 'accepted_name' => 'Ana María Restrepo', 'signature_kind' => 'drawn', 'total' => '1500000.00'])
        ->and($now->signature)->toBe(sqpSignature())
        ->and(SalesQuoteEvent::withoutWorkspaceScope()->where('quote_id', $quote->id)->where('kind', 'accepted')->first()->data)->toMatchArray(['by' => 'contact', 'verified' => 'whatsapp']);

    expect(sqpText(sqpOpen($this, $quote)))->toContain('Confirmó que es su WhatsApp');

    // Ese código ya se usó: repetirlo muestra la aceptada.
    sqcType($this, $quote, $step, $message->secret)->assertStatus(303);
    expect(collect(sqtHistory($quote))->filter(fn ($k) => $k === 'accepted'))->toHaveCount(1);
});

it('un código que no es no la acepta; a los cinco intentos deja de servir y puede pedir otro', function () {
    $quote = sqcQuote($this);
    $step = sqcStep(sqpSign($this, $quote));
    [$code] = sqcCodes($this);
    $wrong = $code === '111111' ? '222222' : '111111';
    expect(sqpText(sqcType($this, $quote, $step, $wrong)->assertStatus(422)))->toContain('Ese código no es. Te quedan 4 intentos.')
        ->and(sqpText(sqcType($this, $quote, $step, '12ab')->assertStatus(422)))->toContain('Escribe los seis números del código.');
    foreach (range(1, 3) as $i) {
        sqcType($this, $quote, $step, $wrong)->assertStatus(422);
    }
    expect(sqpText(sqcType($this, $quote, $step, $wrong)->assertStatus(422)))->toContain('Ese código ya no sirve. Pide otro.')
        ->and(sqpText(sqcType($this, $quote, $step, $code)->assertStatus(422)))->toContain('Ese código ya no sirve. Pide otro.')->and(sqtNow($this, $quote)->status)->toBe('sent');

    $this->travel(40)->seconds();
    expect(sqpPost($this, $quote, 'codigo', ['intento' => $step, 'otro' => 'whatsapp'])->assertStatus(303)->headers->get('Location'))->toContain('codigo='.$step);
    expect(sqcCodes($this))->toHaveCount(2)->and(sqpText(sqpOpen($this, $quote, '?codigo='.$step)))->toContain('Te mandamos otro código');
    sqcType($this, $quote, $step, sqcCodes($this)[1])->assertStatus(303);
    expect(sqtNow($this, $quote)->status)->toBe('accepted');
});

it('el código vence a los diez minutos; lo que firmó, no', function () {
    $quote = sqcQuote($this);
    $step = sqcStep(sqpSign($this, $quote));
    $this->travel(11)->minutes();
    expect(sqpText(sqcType($this, $quote, $step, sqcCodes($this)[0])->assertStatus(422)))->toContain('Ese código ya no sirve. Pide otro.');
    sqpPost($this, $quote, 'codigo', ['intento' => $step, 'otro' => 'whatsapp'])->assertStatus(303);
    sqcType($this, $quote, $step, sqcCodes($this)[1])->assertStatus(303);
    expect(sqtNow($this, $quote)->only(['status', 'accepted_name']))->toBe(['status' => 'accepted', 'accepted_name' => 'Ana María Restrepo']);

    // Al otro día ya no está: vuelve a firmar.
    $other = sqcQuote($this, ['title' => 'Otra']);
    $step = sqcStep(sqpSign($this, $other));
    $this->travel(2)->hours();
    expect(sqpText(sqpOpen($this, $other, '?codigo='.$step)))->toContain('Se venció el tiempo para escribir el código')->toContain('Tu nombre y apellido')
        ->and(sqpText(sqcType($this, $other, $step, '111111')))->toContain('Se venció el tiempo para escribir el código');
});

it('puede pedir que le llegue al correo, y «Cambiar algo» le devuelve lo que escribió', function () {
    $quote = sqcQuote($this);
    $extra = $quote->items->firstWhere('optional', true)->publicId();
    $step = sqcStep(sqpSign($this, $quote, ['con' => [$extra]]));
    expect(sqpText(sqpOpen($this, $quote, '?codigo='.$step)))->toContain('Mandarlo a mi correo')->toContain('a•••@example.com');
    // Sin esperar: la espera es para pedir otro por el mismo lado.
    sqpPost($this, $quote, 'codigo', ['intento' => $step, 'otro' => 'email'])->assertStatus(303);
    $mail = $this->mailer->dispatched[1];
    expect(sqcVia($this))->toBe(['whatsapp', 'email'])->and($mail->kind->value)->toBe('authentication')->and($mail->context['html'])->toContain(SecretText::MASK)->not->toContain($mail->secret)
        ->and($mail->context['subject'])->not->toContain($mail->secret)->and(sqpText(sqpOpen($this, $quote, '?codigo='.$step)))->toContain('a tu correo a•••@example.com');

    $back = (string) sqpOpen($this, $quote, '?corregir='.$step)->getContent();
    expect($back)->toContain('value="Ana María Restrepo"')->toContain('name="con[]" value="'.$extra.'" form="f-aceptar" checked');
    // El que ya le llegó sigue sirviendo: no se le manda otro.
    $again = sqcStep(sqpSign($this, $quote, ['nombre' => 'Ana M. Restrepo']));
    expect($again)->not->toBe($step)->and(sqcCodes($this))->toHaveCount(2);
    sqcType($this, $quote, $again, $mail->secret)->assertStatus(303);
    expect(sqtNow($this, $quote)->only(['status', 'accepted_name', 'total']))->toBe(['status' => 'accepted', 'accepted_name' => 'Ana M. Restrepo', 'total' => '1200000.00']);
});

it('por un número oficial y sin un chat abierto sale con la plantilla de códigos; sin ella, por correo', function () {
    $chat = sqcChat($this);
    bookingIn($this->ws, fn () => $chat->forceFill(['window_expires_at' => now()->subHour()])->save());
    $quote = sqcQuote($this);
    sqcStep(sqpSign($this, $quote));
    expect(sqcVia($this))->toBe(['email']);

    bookingIn($this->ws, fn () => WaTemplate::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $chat->channel_account_id, 'name' => 'codigo_de_comprobacion', 'language' => 'es', 'category' => 'AUTHENTICATION',
        'status' => 'APPROVED', 'components' => [['type' => 'BODY'], ['type' => 'BUTTONS', 'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE']]]], 'synced_at' => now()]));
    $other = sqcQuote($this, ['title' => 'Otra']);
    sqcStep(sqpSign($this, $other));
    $sent = $this->mailer->dispatched[1];
    expect(sqcVia($this))->toBe(['email', 'whatsapp'])->and($sent->context['wa_template']['name'])->toBe('codigo_de_comprobacion')->and($sent->kind->value)->toBe('authentication');
});

it('sin a dónde mandarlo, no le pide la firma: le dice que escriba y con qué', function () {
    bookingIn($this->ws, fn () => $this->ana->forceFill(['email' => null, 'phone' => null])->save());
    $quote = sqcQuote($this, [], false);
    $page = sqpOpen($this, $quote);
    expect(sqpText($page))->toContain('pide un código para aceptar y no tenemos a dónde mandártelo')->not->toContain('Tu nombre y apellido');
    sqpPost($this, $quote, 'aceptar', ['v' => 1, 'nombre' => 'Ana Ruiz'])->assertStatus(303);
    expect(sqtNow($this, $quote)->status)->toBe('sent')->and($this->mailer->dispatched)->toBe([]);
});

it('si el código no sale, no la deja aceptada, se lo dice y el equipo se entera una vez', function () {
    $quote = sqcQuote($this);
    $this->mailer->respondWith(fn () => DispatchResult::denied('suppressed'));
    foreach (range(1, 2) as $i) {
        expect(sqpText(sqpSign($this, $quote)->assertStatus(422)))->toContain('No pudimos mandarte el código');
    }
    expect(sqtNow($this, $quote)->status)->toBe('sent')->and(array_unique(sqtNotices('quote.no_code')))->toHaveCount(1)
        ->and(sqtNotices('quote.no_code')[0])->toContain('Ana Ruiz quiso aceptar tu cotización y no pudo');
});

it('si el negocio la cambió mientras buscaba el código, ve qué cambió y no queda aceptada', function () {
    $quote = sqcQuote($this);
    $step = sqcStep(sqpSign($this, $quote));
    sqtChange($this, $quote, ['lines' => [['name' => 'Pintar fachada e interiores', 'quantity' => '1', 'price' => '1350000']]]);
    expect(sqpText(sqpOpen($this, $quote, '?codigo='.$step)))->toContain('Cambió mientras la leías')->toContain('$1.350.000')->toContain('Tu nombre y apellido')
        ->and(sqpText(sqcType($this, $quote, $step, sqcCodes($this)[0])->assertStatus(409)))->toContain('Cambió mientras la leías')->and(sqtNow($this, $quote)->status)->toBe('sent');
});

it('dos personas con el mismo enlace: queda lo que firmó quien tiene el código', function () {
    $quote = sqcQuote($this);
    $ana = sqcStep(sqpSign($this, $quote));
    $other = sqcStep(sqpSign($this, $quote, ['nombre' => 'Pedro Gómez']));
    expect($other)->not->toBe($ana)->and(sqcCodes($this))->toHaveCount(1);
    sqcType($this, $quote, $ana, sqcCodes($this)[0])->assertStatus(303);
    expect(sqtNow($this, $quote)->accepted_name)->toBe('Ana María Restrepo');
    // Quien llega después ve la aceptada, no un error.
    sqcType($this, $quote, $other, sqcCodes($this)[0])->assertStatus(303);
    expect(sqpText(sqpOpen($this, $quote, '?codigo='.$other)))->toContain('Ana María Restrepo')->not->toContain('Escribe el código');
});

it('por un número no oficial sale aunque el chat lleve días quieto, y queda en ese chat', function () {
    sqcKeep($this);
    $chat = sqcChat($this);
    bookingIn($this->ws, function () use ($chat) {
        ChannelAccount::query()->whereKey($chat->channel_account_id)->update(['provider' => 'zender']);
        $chat->forceFill(['window_expires_at' => null, 'awaiting_since' => now()->subHour()])->save();
    });
    sqcStep(sqpSign($this, sqcQuote($this)));
    $message = Message::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->sole();
    expect(sqcVia($this))->toBe(['whatsapp'])->and($message->conversation_id)->toBe($chat->id)->and(bookingIn($this->ws, fn () => $chat->refresh()->awaiting_since))->not->toBeNull();
});

it('el intento de otra cotización no sirve en esta, y no se mandan códigos sin parar', function () {
    $quote = sqcQuote($this);
    $other = sqcQuote($this, ['title' => 'Otra']);
    $step = sqcStep(sqpSign($this, $other));
    sqcType($this, $quote, $step, sqcCodes($this)[0]);
    sqcType($this, $quote, 'nada', sqcCodes($this)[0]);
    expect(sqtNow($this, $quote)->status)->toBe('sent')->and(sqtNow($this, $other)->status)->toBe('sent');

    expect(sqpText(sqpPost($this, $other, 'codigo', ['intento' => $step, 'otro' => 'whatsapp'])->assertStatus(429)))->toContain('Espera');
    foreach (range(1, 4) as $i) {
        $this->travel(2)->minutes();
        sqpPost($this, $other, 'codigo', ['intento' => $step, 'otro' => 'whatsapp']);
    }
    expect(sqcCodes($this))->toHaveCount(3);
});

it('una cotización no guarda firmas sin parar: la más vieja le deja su lugar a la de ahora, que sí sirve', function () {
    $quote = sqcQuote($this);
    $steps = array_map(fn (string $letter): string => sqcStep(sqpSign($this, $quote, ['nombre' => 'Ana Restrepo '.$letter])), range('A', chr(ord('A') + AcceptCode::WAITING)));
    $signed = fn (string $step): ?array => bookingIn($this->ws, fn () => app(AcceptCode::class)->signed($this->ws, $quote, $step));
    expect($signed($steps[0]))->toBeNull()
        ->and($signed($steps[1])['nombre'] ?? null)->toBe('Ana Restrepo B')
        ->and($signed($steps[AcceptCode::WAITING])['nombre'] ?? null)->toBe('Ana Restrepo '.chr(ord('A') + AcceptCode::WAITING));
});

it('al equipo y al pago no se les pide', function () {
    $quote = sqcQuote($this);
    sqtDo($this, fn (QuoteDesk $d) => $d->accept($quote, QuoteAcceptance::staff($this->owner->id)));
    expect(sqtNow($this, $quote)->status)->toBe('accepted')->and($this->mailer->dispatched)->toBe([]);
});
