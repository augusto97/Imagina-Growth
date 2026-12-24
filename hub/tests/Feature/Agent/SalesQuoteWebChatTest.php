<?php

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteInput;
use App\Domain\SalesQuotes\Support\QuoteLink;

require_once __DIR__.'/../Messaging/Support/WebChatCheckFixtures.php';

/*
 * Las cotizaciones en el chat de la web (0.92.0, con «Comprobar quién es» de la 0.90.0): las de otra parte, solo si comprobó quién es; la que
 * le mandaron en ese mismo chat, siempre. Escribir el correo de alguien no muestra su nombre.
 */

beforeEach(function () {
    checkSetUp($this);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6, 'persona_name' => 'Sofía',
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false], 'permissions' => [OwnThings::QUOTE => 'team']]));
    $this->ai = FakeAiGateway::install();
});

function sqwQuote($test, string $title, string $price, ?Conversation $chat = null, $contact = null): SalesQuote
{
    return ($test->in)(function () use ($test, $title, $price, $chat, $contact) {
        $desk = app(QuoteDesk::class);
        $quote = $desk->create(QuoteInput::from(['title' => $title, 'lines' => [['name' => $title ?: 'Resanar el techo', 'quantity' => '1', 'price' => $price]]]), $contact ?? $test->ana, $chat, userId: $test->owner->id);

        return $desk->sent($quote, $chat !== null ? 'web' : 'whatsapp', $test->owner->id);
    });
}

/** Lo que recibió la IA la última vez que usó una herramienta. */
function sqwOut($test, int $call = 0): array
{
    $turn = ($test->in)(fn () => AgentTurn::query()->orderByDesc('created_at')->orderByDesc('id')->firstOrFail());

    return (array) json_decode((string) ($turn->tool_calls[$call]['output'] ?? ''), true);
}

function sqwOpen($test, SalesQuote $quote): string
{
    $url = ($test->in)(fn () => QuoteLink::url($test->ws->fresh(), $quote));

    return (string) $test->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 13) Chrome/130.0 Mobile Safari/537.36')->get((string) parse_url($url, PHP_URL_PATH))->assertOk()->getContent();
}

it('pregunta por su cotización: primero comprueba quién es, y después le contesta con todas las suyas', function () {
    $quote = sqwQuote($this, 'Pintar la fachada', '900000');
    $this->ai->callTool('my_quotes', [])->reply('Para contarte, comprueba que eres tú en la tarjeta.');
    $token = checkSay($this, '¿Ya vieron mi cotización?')->assertCreated()->json('chat_token');
    expect(sqwOut($this))->toMatchArray(['needs_identity' => true])->and(json_encode($this->ai->requests[0]['request']->messages))->not->toContain('900');

    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    $this->travel(20)->seconds();
    $this->ai->callTool('my_quotes', [])->reply('Tu cotización sigue abierta.');
    checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => checkLastCode()])->assertOk();
    $out = sqwOut($this);
    expect(array_column($out['quotes'], 'number'))->toBe([$quote->number])->and($out['quotes'][0]['total'])->toBe('$900.000')->and($out['note'])->not->toContain('mismo chat');
});

it('la que le mandaron en ese chat se la dice sin pedirle nada, y solo esa', function (bool $asks) {
    $other = sqwQuote($this, 'Pintar la fachada', '900000');
    checkSwitch($this, $this->widget, $asks);
    $this->ai->reply('¡Hola!');
    $token = checkSay($this, 'Hola, quiero una cotización')->assertCreated()->json('chat_token');
    $chat = checkChat($this, $token);
    ($this->in)(fn () => $chat->forceFill(['contact_id' => $this->ana->id])->save());
    $here = sqwQuote($this, 'Resanar el techo', '250000', $chat);
    $this->ai->callTool('my_quotes', [])->reply('Vale hasta el lunes.');
    $this->travel(1)->minutes();
    ($this->in)(fn () => Conversation::query()->whereKey($chat->id)->update(['contact_id' => $this->ana->id]));
    checkSay($this, '¿Hasta cuándo vale?', $token);
    $out = sqwOut($this);
    expect(array_column($out['quotes'] ?? [], 'number'))->toBe([$here->number])->not->toContain($other->number)->and($out['note'])->toContain('mismo chat');
})->with(['con «Comprobar quién es»' => [true], 'sin eso' => [false]]);

it('la página no dice de quién es la ficha si escribió el correo de otra persona', function () {
    $this->travel(2)->days(); // Ana ya era clienta
    $this->ai->reply('¡Hola!');
    $chat = checkChat($this, checkSay($this, 'Hola, soy ana@correo.co')->assertCreated()->json('chat_token'));
    $quote = sqwQuote($this, '', '250000', $chat);
    ($this->in)(fn () => Conversation::query()->whereKey($chat->id)->update(['contact_id' => $this->ana->id]));
    $page = sqwOpen($this, $quote);
    expect($page)->toContain('Tu cotización')->not->toContain('Ana');

    // Por WhatsApp, o si ya lo comprobó, es ella.
    expect(sqwOpen($this, sqwQuote($this, '', '90000')))->toContain('Ana');
    checkSwitch($this, $this->widget, false);
    expect(sqwOpen($this, $quote))->toContain('Ana');
});
