<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AgentCharges;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Tools\AgentToolbox;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Domain\Workspaces\Models\AuditLog;
use App\Support\Pii\BlindIndex;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/../Leads/LeadsHelpers.php';

/*
 * El agente cobra (0.80.0, inteligencia.md §6.21): solo si el negocio lo prende, solo lo que está en su lista y con ese
 * valor, con tope por persona y por día. La pasarela es de mentiras (Http::fake).
 */

const CHARGE_ITEMS = [
    ['key' => 'consulta', 'concept' => 'Consulta inicial', 'amount' => '80000', 'kind' => 'payment', 'when' => 'Quiere la primera sesión'],
    ['key' => 'anticipo', 'concept' => 'Plan mensual', 'amount' => '150000', 'kind' => 'deposit'],
];

beforeEach(function () {
    leadsSetUp($this);
    Queue::fake([QualifyLeadWithAi::class, RescoreLeadHistory::class]);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->dispatcher = FakeMessageDispatcher::install();
    $this->sent = [];
    Http::fake(['https://api.mercadopago.com/*' => function (HttpRequest $r) {
        $this->sent[] = $r->data();

        return Http::response(['id' => 'pref-'.count($this->sent), 'init_point' => 'https://www.mercadopago.com.co/checkout/v1/redirect?pref_id='.count($this->sent)], 201);
    }]);
    $wa = leadsRun($this, fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001', 'is_default' => true]));
    $this->contact = leadsRun($this, fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'phone' => '+573001234567',
        'phone_bidx' => BlindIndex::phone($this->ws->id, '+573001234567'), 'country' => 'CO']));
    $this->conversation = leadsRun($this, fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $wa->id,
        'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]));
    $this->account = leadsRun($this, fn () => PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'name' => 'MP', 'mode' => 'production', 'currency' => 'COP',
        'country' => 'CO', 'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'APP_USR-prueba'], 'external_id' => '1']));
    $this->rules = fn (array $charges) => leadsRun($this, fn () => AgentSettings::query()->updateOrCreate(['workspace_id' => $this->ws->id], ['enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false], 'charges' => $charges]));
    $this->on = ['enabled' => true, 'currency' => 'COP', 'items' => CHARGE_ITEMS];
    $this->say = function (string $text): AgentTurn {
        $inbound = leadsRun($this, fn () => Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->conversation->channel_account_id,
            'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.uniqid(), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
            'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $this->conversation->id]));
        leadsRun($this, fn () => app(ConversationAgent::class)->onInbound($this->conversation->fresh(), $inbound));

        return leadsRun($this, fn () => AgentTurn::query()->where('inbound_message_id', $inbound->id)->firstOrFail());
    };
    $this->tools = fn (bool $organizing = true, bool $isTest = false) => leadsRun($this, function () use ($organizing, $isTest) {
        $run = new AgentRun($this->ws, AgentSettings::query()->where('workspace_id', $this->ws->id)->firstOrFail(), null, $isTest ? null : $this->conversation, $isTest ? null : $this->contact, $isTest);
        $run->organizing = $organizing;

        return collect(app(AgentToolbox::class)->for($run))->keyBy('name');
    });
    $this->charge = fn (string $key) => leadsRun($this, fn () => (($this->tools)()['send_charge']->handler)(['charge' => $key]));
});

it('cobra lo que está en la lista con ese valor, y queda en el chat y en la auditoría', function () {
    ($this->rules)($this->on);
    $ai = FakeAiGateway::install()->callTool('send_charge', ['charge' => 'consulta'])->reply('¡Listo! La consulta inicial son $80.000. Aquí puedes pagarla.');
    $turn = ($this->say)('Sí, quiero pagar la consulta inicial');

    expect($ai->requests[0]['tools'])->toContain('send_charge')
        ->and($ai->requests[0]['request']->system)->toContain('Con send_charge cobras solo lo que está en su lista')
        ->and($turn->status)->toBe('replied');
    $link = leadsRun($this, fn () => PaymentLink::query()->sole());
    expect($link->amount)->toBe('80000.00')->and($link->concept)->toBe('Consulta inicial')->and($link->created_via)->toBe('ai')->and($link->created_by)->toBeNull()
        ->and($link->conversation_id)->toBe($this->conversation->id)->and($link->contact_id)->toBe($this->contact->id)
        ->and($this->sent)->toHaveCount(1);
    // El enlace va aunque la IA no lo escriba.
    expect((string) end($this->dispatcher->dispatched)->context['text'])->toContain('$80.000')->toContain((string) $link->url);
    $log = leadsRun($this, fn () => AuditLog::query()->where('action', 'payments.link_created')->sole());
    expect($log->user_id)->toBeNull()->and($log->changes['via'] ?? null)->toBe('ai');
});

it('un valor que no está en la lista no sale, y decir el de la lista no es inventar', function () {
    ($this->rules)($this->on);
    FakeAiGateway::install()->reply('La consulta inicial cuesta $80.000. ¿Quieres que te mande el enlace?');
    expect(($this->say)('¿Cuánto vale la consulta?')->status)->toBe('replied');
    FakeAiGateway::install()->callTool('send_charge', ['charge' => 'consulta'])->reply('Te la dejo en $60.000.')->reply('Te la dejo en $60.000.')->reply('Te la dejo en $60.000.');
    expect(($this->say)('¿Me haces un descuento?')->status)->not->toBe('replied');
    expect(($this->charge)('regalo')['ok'])->toBeFalse();
});

it('no se ofrece apagado, sin lista, sin cuenta, en otra moneda ni en una sugerencia', function () {
    foreach ([['enabled' => false] + $this->on, ['items' => []] + $this->on, ['currency' => 'USD'] + $this->on] as $charges) {
        ($this->rules)($charges);
        expect(($this->tools)()->has('send_charge'))->toBeFalse();
    }
    ($this->rules)($this->on);
    expect(($this->tools)()->has('send_charge'))->toBeTrue()->and(($this->tools)(false)->has('send_charge'))->toBeFalse();
    // En «Pruébalo» responde como si cobrara, sin crear nada.
    $out = leadsRun($this, fn () => (($this->tools)(true, true)['send_charge']->handler)(['charge' => 'anticipo']));
    expect($out['ok'])->toBeTrue()->and($out)->not->toHaveKey('url')->and($this->sent)->toBe([]);
    leadsRun($this, fn () => $this->account->forceFill(['status' => 'error'])->save());
    expect(($this->tools)()->has('send_charge'))->toBeFalse();
});

it('repite el enlace pendiente en vez de crear otro, y para en el tope por persona y por día', function () {
    ($this->rules)(['per_person' => 1, 'per_day' => 2] + $this->on);
    $first = ($this->charge)('consulta');
    expect(($this->charge)('consulta')['url'])->toBe($first['url'])->and($this->sent)->toHaveCount(1);
    expect(($this->charge)('anticipo'))->toMatchArray(['ok' => false])->and($this->sent)->toHaveCount(1);
    // Los de otras personas cuentan para el tope del día.
    ($this->rules)(['per_person' => 5, 'per_day' => 1] + $this->on);
    expect(($this->charge)('anticipo')['ok'])->toBeFalse();
    ($this->rules)(['per_person' => 5, 'per_day' => 5] + $this->on);
    expect(($this->charge)('anticipo')['ok'])->toBeTrue()->and($this->sent)->toHaveCount(2);
});

it('el enlace para pagar una cotización no se reutiliza para otro cobro igual', function () {
    ($this->rules)($this->on);
    $first = ($this->charge)('anticipo');
    leadsRun($this, fn () => PaymentLink::query()->sole()->forceFill(['sales_quote_id' => strtoupper((string) Str::ulid())])->save());

    expect(($this->charge)('anticipo')['url'])->not->toBe($first['url'])->and($this->sent)->toHaveCount(2);
});

it('se edita en el borrador y se publica; prendido pide al menos un cobro', function () {
    ($this->rules)([]);
    $url = "/api/w/{$this->ws->publicId()}/agent/settings";
    $this->actingAs($this->owner);
    $this->putJson($url, ['draft' => true, 'charges' => ['enabled' => true, 'items' => []]])->assertUnprocessable()->assertJsonValidationErrors('charges.items');
    $this->putJson($url, ['draft' => true, 'charges' => ['enabled' => true, 'items' => [['concept' => 'Consulta', 'amount' => 0]]]])->assertUnprocessable();
    $saved = $this->putJson($url, ['draft' => true, 'charges' => ['enabled' => true, 'items' => [['concept' => ' Consulta  inicial ', 'amount' => 80000]]]])->assertOk()->json('settings.charges');
    // La moneda es la de la cuenta de cobros.
    expect($saved)->toMatchArray(['enabled' => true, 'currency' => 'COP', 'per_person' => 2, 'per_day' => 20])
        ->and($saved['items'][0])->toMatchArray(['key' => 'c1', 'concept' => 'Consulta inicial', 'amount' => '80000.00', 'kind' => 'payment']);
    // Hasta publicar, los chats siguen sin cobrar.
    expect(($this->tools)()->has('send_charge'))->toBeFalse();
});

it('limpia la lista: claves repetidas, textos vacíos y topes', function () {
    $rules = AgentCharges::normalize(['enabled' => 1, 'per_person' => 99, 'items' => [['key' => 'a', 'concept' => 'Uno', 'amount' => '10'], ['key' => 'a', 'concept' => 'Dos', 'amount' => '20'], ['concept' => '', 'amount' => 5], ['concept' => 'Gratis', 'amount' => 0]]]);
    expect(array_column($rules['items'], 'key'))->toBe(['a', 'a_2'])->and($rules['per_person'])->toBe(AgentCharges::PER_PERSON_MAX)
        ->and(AgentCharges::normalize(null))->toBe(['enabled' => false, 'currency' => null, 'per_person' => 2, 'per_day' => 20, 'items' => []]);
});
