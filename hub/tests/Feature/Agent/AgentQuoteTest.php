<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\ProcedureTemplates;
use App\Domain\Intelligence\Ai\Agent\Support\ReplyGuard;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Intelligence\Ai\Support\ExactFigures;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Quotes\Chat\QuoteAgentTools;
use App\Domain\Quotes\Models\Quote;
use App\Domain\Quotes\Models\QuoteCalculator;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Domain\Services\Leads\Models\Lead;
use App\Support\Pii\BlindIndex;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../Leads/LeadsHelpers.php';
require_once __DIR__.'/../Quotes/QuoteFixtures.php';

/*
 * El agente cotiza con tu cotizador (0.33.0, revisión de módulos K6): hace las preguntas del cotizador, el rango lo
 * calcula el hub (`QuoteEngine`) y queda registrada la cotización con su lead. La IA nunca inventa el precio.
 */

beforeEach(function () {
    leadsSetUp($this);
    Queue::fake([QualifyLeadWithAi::class, RescoreLeadHistory::class]);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->dispatcher = FakeMessageDispatcher::install();
    $this->account = leadsRun($this, fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001', 'is_default' => true]));
    $this->contact = leadsRun($this, fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'phone' => '+573001234567',
        'phone_bidx' => BlindIndex::phone($this->ws->id, '+573001234567'), 'country' => 'CO']));
    $this->conversation = leadsRun($this, fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->account->id,
        'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]));
    leadsRun($this, fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
});

function quoteChatTurn($test, string $text): AgentTurn
{
    $inbound = leadsRun($test, fn () => Message::query()->create([
        'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $test->account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'provider_message_id' => 'wamid.'.uniqid(), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
        'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $test->conversation->id,
    ]));
    leadsRun($test, fn () => app(ConversationAgent::class)->onInbound($test->conversation->fresh(), $inbound));

    return leadsRun($test, fn () => AgentTurn::query()->where('inbound_message_id', $inbound->id)->firstOrFail());
}

/** La herramienta del agente para un turno armado a mano (prueba del panel o sin conversación). */
function quoteTool($test, string $name, bool $isTest): AiTool
{
    $run = new AgentRun($test->ws, leadsRun($test, fn () => AgentSettings::current($test->ws->id)), null, $isTest ? null : $test->conversation, $isTest ? null : $test->contact, $isTest);

    return collect(leadsRun($test, fn () => app(QuoteAgentTools::class)->for($run)))->firstWhere('name', $name);
}

it('el agente hace las preguntas del cotizador, responde el rango calculado y deja la cotización con su lead', function () {
    $calculator = quoteCalculator($this->ws);
    $answers = [['key' => 'area', 'value' => '40 m2'], ['key' => 'tipo', 'value' => 'Esmalte'], ['key' => 'extras', 'value' => 'techo']];
    $ai = FakeAiGateway::install()
        ->callTool('list_quote_calculators', [])
        ->callTool('calculate_quote', ['calculator_id' => $calculator->publicId(), 'answers' => $answers])
        // Repetir el cálculo con lo mismo no crea otra cotización.
        ->callTool('calculate_quote', ['calculator_id' => $calculator->publicId(), 'answers' => $answers])
        ->reply('Para 40 m² en esmalte con techo, el estimado está entre $686.000 y $839.000. El equipo te confirma el precio final.');
    $turn = quoteChatTurn($this, 'Hola, ¿cuánto me cobran por pintar 40 metros en esmalte, también el techo?');

    expect($ai->requests[0]['tools'])->toContain('list_quote_calculators', 'calculate_quote')
        ->and($ai->requests[0]['request']->system)->toContain('calculate_quote');
    $calls = collect($turn->tool_calls);
    // El cotizador va sin precios, multiplicadores ni notas internas.
    expect($calls[0]['output'])->toContain('Área a pintar')->toContain('esmalte')
        ->not->toContain('unit_price')->not->toContain('multiplier')->not->toContain('12000')->not->toContain('Margen');
    $out = json_decode($calls[1]['output'], true);
    expect($out)->toMatchArray(['ok' => true, 'min' => '686000', 'max' => '839000', 'currency' => 'COP', 'saved' => true, 'note' => 'Incluye materiales.']);

    expect($turn->status)->toBe('replied')
        ->and((string) end($this->dispatcher->dispatched)->context['text'])->toContain('$686.000')->toContain('$839.000');

    $quote = leadsRun($this, fn () => Quote::query()->sole());
    expect($quote->contact_id)->toBe($this->contact->id)->and($quote->publicId())->toBe($out['quote_id'])
        ->and((string) $quote->estimate_min)->toStartWith('686000')->and((string) $quote->estimate_max)->toStartWith('839000')
        ->and($quote->answers)->toEqual(['area' => 40, 'tipo' => 'esmalte', 'extras' => ['techo']]);
    $lead = leadsRun($this, fn () => Lead::query()->where('contact_id', $this->contact->id)->sole());
    expect($quote->lead_id)->toBe($lead->id)->and((float) $lead->value_ws)->toBe(763000.0);
});

it('sin las respuestas que pide no calcula ni guarda; un ID que no es del cotizador falla con el motivo', function () {
    quoteCalculator($this->ws);
    quoteCalculator($this->ws, ['name' => 'Pisos']);
    $tool = quoteTool($this, 'calculate_quote', false);
    $calculator = leadsRun($this, fn () => QuoteCalculator::query()->where('name', 'Pintura de interiores')->sole());

    $out = leadsRun($this, fn () => ($tool->handler)(['calculator_id' => $calculator->publicId(), 'answers' => [['key' => 'tipo', 'value' => 'vinilo']]]));
    expect($out['ok'])->toBeFalse()->and($out['missing'])->not->toBeEmpty()
        ->and(leadsRun($this, fn () => Quote::query()->count()))->toBe(0);

    expect(fn () => leadsRun($this, fn () => ($tool->handler)(['calculator_id' => 'qc_NOEXISTE', 'answers' => []])))
        ->toThrow(InvalidArgumentException::class);
});

it('en «Pruébalo» calcula el mismo rango sin guardar nada', function () {
    $calculator = quoteCalculator($this->ws);
    $tool = quoteTool($this, 'calculate_quote', true);
    $out = leadsRun($this, fn () => ($tool->handler)(['calculator_id' => $calculator->publicId(), 'answers' => [['key' => 'area', 'value' => '10'], ['key' => 'tipo', 'value' => 'vinilo']]]));

    // 50.000 + 10 × 12.000 = 170.000, por debajo del mínimo de 300.000: el rango sale del mínimo.
    expect($out)->toMatchArray(['ok' => true, 'min' => '270000', 'max' => '330000', 'saved' => false])
        ->and(leadsRun($this, fn () => Quote::query()->count()))->toBe(0)
        ->and(leadsRun($this, fn () => Lead::query()->count()))->toBe(0);
});

it('sin cotizador activo no ofrece las herramientas y el procedimiento «cotizar» sigue pasando a una persona', function () {
    quoteCalculator($this->ws, ['status' => 'paused']);
    $ai = FakeAiGateway::install()->reply('Hola, ¿qué servicio te interesa cotizar?');
    quoteChatTurn($this, 'Hola, quiero una cotización');

    expect($ai->requests[0]['tools'])->not->toContain('calculate_quote')->not->toContain('list_quote_calculators')
        ->and($ai->requests[0]['request']->system)->not->toContain('calculate_quote');
    $template = ProcedureTemplates::find('cotizar');
    expect($template['tools'])->toContain('calculate_quote', 'get_qualification')
        ->and($template['steps'])->toContain('calculate_quote')
        ->and($template['handoff'])->toContain('pasa el chat a una persona');
});

it('apagar la habilidad «Cotizar con tu cotizador» quita las herramientas', function () {
    quoteCalculator($this->ws);
    leadsRun($this, fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['skills' => json_encode(['quotes' => false])]));
    $ai = FakeAiGateway::install()->reply('Hola, ¿qué servicio te interesa?');
    quoteChatTurn($this, 'Hola, quiero cotizar');

    expect($ai->requests[0]['tools'])->not->toContain('calculate_quote');
});

it('el validador de cifras acepta el rango de calculate_quote y pide la consulta si el precio no salió de ahí', function () {
    $guard = app(ReplyGuard::class);
    $calc = ['name' => 'calculate_quote', 'input' => [], 'output' => ['ok' => true, 'min' => '686000', 'max' => '839000'], 'error' => null];
    $list = ['name' => 'list_quote_calculators', 'input' => [], 'output' => ['calculators' => []], 'error' => null];

    expect($guard->check('El estimado está entre $686.000 y $839.000.', [$calc], [], [])['ok'])->toBeTrue();
    $invented = $guard->check('Te cuesta $700.000.', [$list], [], []);
    expect($invented['ok'])->toBeFalse()->and($invented['needs_lookup'])->toBeTrue();
});

it('en una frase de dinero, el número que escribió el cliente no respalda un precio (0.42.0)', function () {
    $guard = app(ReplyGuard::class);
    $search = ['name' => 'search_products', 'input' => [], 'output' => ['found' => true, 'products' => [['name' => 'Camiseta', 'price' => '250']]], 'error' => null];
    $customer = ['¿Me la dejas en 200?'];

    // El precio de la tienda pasa; el que propuso el cliente, no (ni con signo, ni con «pesos», ni con «precio»).
    expect($guard->check('La camiseta cuesta $250.', [$search], [], $customer)['ok'])->toBeTrue();
    foreach (['Listo, te la dejo en $200.', 'Te la dejo en 200 pesos.', 'Precio especial para ti: 200.'] as $reply) {
        $check = $guard->check($reply, [$search], [], $customer);
        expect($check['ok'])->toBeFalse()->and($check['unknown'])->not->toBe([]);
    }
    // Un descuento que pidió el cliente tampoco, salvo que lo diga la ficha.
    expect($guard->check('Te doy el 15 % de descuento.', [$search], [], ['¿me das 15% de descuento?'])['ok'])->toBeFalse()
        ->and($guard->check('Te doy el 15 % de descuento.', [$search], ['promos' => 'Descuento del 15 % en la segunda.'], ['¿me das 15% de descuento?'])['ok'])->toBeTrue();
    // Una cantidad que escribió sigue valiendo, también junto a un precio.
    expect($guard->check('Perfecto, anoto 7 para tu pedido.', [$search], [], ['quiero 7'])['ok'])->toBeTrue()
        ->and($guard->check('Las 7 camisetas cuestan $250 cada una.', [$search], [], ['quiero 7'])['ok'])->toBeTrue()
        ->and(ExactFigures::amounts("Hola, son 40 m².\nCuesta $250 y 1,2 millones el resto. Te anoto 7. Precio final: 300."))
        ->toBe("\$250\n1,2 millones\n300");
});
