<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Message;
use App\Domain\Strategies\Support\StrategyCache;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * «Pruébalo desde tu celular» (0.20.0, docs/diseno/enfoque-v3.md §5): con WhatsApp conectado, el último paso de la
 * bienvenida trae el enlace de wa.me con el saludo y su QR, y muestra en vivo el chat que llega desde el celular con la
 * respuesta del agente: solo lo de este negocio y solo lo que llegó después de abrir el paso.
 */

beforeEach(function () {
    FakeAiGateway::install();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00', 'America/Bogota'));
    $this->strategyWorld(channels: ['whatsapp']);
    $this->api = "/api/w/{$this->ws->publicId()}/onboarding";
});

/** Un chat de WhatsApp con un mensaje del cliente y, si se pide, la respuesta del agente. */
function tryChat($test, Workspace $ws, string $in, ?string $reply = null, ?CarbonImmutable $at = null): string
{
    return app(CurrentWorkspace::class)->run($ws, function () use ($ws, $in, $reply, $at): string {
        $at ??= CarbonImmutable::now();
        $account = (string) DB::table('channel_accounts')->where('workspace_id', $ws->id)->where('channel', 'whatsapp')->value('id');
        $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Laura', 'phone' => '+57310'.random_int(1000000, 9999999)]);
        $conversation = strtoupper((string) Str::ulid());
        DB::table('conversations')->insert(['id' => $conversation, 'workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account,
            'status' => 'open', 'created_at' => $at, 'updated_at' => $at]);
        $inbound = (new Message)->forceFill(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'conversation_id' => $conversation, 'channel_account_id' => $account,
            'channel' => 'whatsapp', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
            'payload' => ['type' => 'text', 'text' => $in], 'created_at' => $at]);
        $inbound->save();
        if ($reply !== null) {
            $out = (new Message)->forceFill(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'conversation_id' => $conversation, 'channel_account_id' => $account,
                'channel' => 'whatsapp', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'sent',
                'payload' => ['type' => 'text', 'text' => $reply], 'created_at' => $at->addSeconds(5), 'sent_at' => $at->addSeconds(5)]);
            $out->save();
            ConversationEvent::record($ws->id, $conversation, 'message', 'ai', ['message' => $out->publicId()]);
        }

        return 'cnv_'.$conversation;
    });
}

it('con WhatsApp conectado trae el enlace con el saludo y su QR; sin WhatsApp, nada', function () {
    $try = collect($this->actingAs($this->owner)->getJson($this->api)->assertOk()->json('steps'))->firstWhere('key', 'try');
    expect($try['whatsapp_link'])->toBe('https://wa.me/573001234567?text='.rawurlencode('Hola, ¿me das información?'))
        ->and($try['whatsapp_qr'])->toStartWith('data:image/svg+xml;base64,');
    expect(base64_decode(substr($try['whatsapp_qr'], strlen('data:image/svg+xml;base64,'))))->toContain('<svg');

    DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->update(['status' => 'disconnected']);
    StrategyCache::bump($this->ws->id);
    $try = collect($this->actingAs($this->owner)->getJson($this->api)->json('steps'))->firstWhere('key', 'try');
    expect($try['whatsapp_link'])->toBeNull()->and($try['whatsapp_qr'])->toBeNull();
});

it('el chat de prueba llega en vivo con la respuesta del agente, solo lo que llegó después de abrir el paso', function () {
    // Un chat de antes de abrir el paso no cuenta.
    tryChat($this, $this->ws, 'Hola, ¿tienen pintura blanca?', 'Sí, tenemos.', CarbonImmutable::now()->subMinutes(10));

    $first = $this->actingAs($this->owner)->getJson("{$this->api}/agent/live")->assertOk()->json();
    expect($first['chat'])->toBeNull()
        ->and(CarbonImmutable::parse($first['since'])->equalTo(CarbonImmutable::now()))->toBeTrue();

    // Llega el mensaje desde el celular: el paso lo ve y espera la respuesta.
    $this->travel(20)->seconds();
    $id = tryChat($this, $this->ws, 'Hola, ¿me das información?');
    $live = $this->actingAs($this->owner)->getJson("{$this->api}/agent/live?since=".urlencode($first['since']))->assertOk()->json();
    expect($live['chat']['id'])->toBe($id)
        ->and($live['chat']['name'])->toBe('Laura')
        ->and($live['chat']['waiting_reply'])->toBeTrue()
        ->and($live['chat']['messages'])->toHaveCount(1)
        ->and($live['chat']['messages'][0])->toMatchArray(['direction' => 'in', 'author' => 'customer', 'text' => 'Hola, ¿me das información?']);

    // Responde el agente: sale como del agente y ya no espera.
    $this->travel(30)->seconds();
    $id = tryChat($this, $this->ws, 'Quiero saber los precios', '¡Hola! Te cuento: el galón de vinilo blanco está en promoción.');
    $live = $this->actingAs($this->owner)->getJson("{$this->api}/agent/live?since=".urlencode($first['since']))->json('chat');
    expect($live['id'])->toBe($id)
        ->and($live['waiting_reply'])->toBeFalse()
        ->and(array_column($live['messages'], 'author'))->toBe(['customer', 'ai']);

    // Un `since` en el futuro (el reloj del navegador corrido) no esconde nada: se toma la hora del servidor.
    $future = $this->actingAs($this->owner)->getJson("{$this->api}/agent/live?since=".urlencode(CarbonImmutable::now()->addHour()->toIso8601String()))->json();
    expect(CarbonImmutable::parse($future['since'])->lessThanOrEqualTo(CarbonImmutable::now()))->toBeTrue();

    $this->actingAs($this->owner)->getJson("{$this->api}/agent/live?since=no-es-fecha")->assertUnprocessable();
});

it('si ese chat lo contesta otro asistente en Meta, lo dice: el agente nunca va a responder ahí (0.87.0)', function () {
    $id = tryChat($this, $this->ws, 'Hola, ¿me das información?');
    $live = fn () => $this->actingAs($this->owner)->getJson("{$this->api}/agent/live?since=".urlencode(CarbonImmutable::now()->subMinute()->toIso8601String()))->json('chat');
    expect($live()['other_assistant'])->toBeFalse();
    DB::table('conversations')->where('id', substr($id, 4))->update(['other_assistant_at' => CarbonImmutable::now(), 'last_inbound_at' => CarbonImmutable::now()]);
    expect($live()['other_assistant'])->toBeTrue()->and($live()['waiting_reply'])->toBeTrue();
});

it('no muestra chats de otro negocio ni a quien no administra la bandeja', function () {
    $other = $this->userWith2fa();
    $otherWs = $this->workspaceFor($other, 'Otro');
    $this->channel('whatsapp', 'active', $otherWs->id);
    $since = $this->actingAs($this->owner)->getJson("{$this->api}/agent/live")->json('since');

    $this->travel(10)->seconds();
    tryChat($this, $otherWs, 'Hola desde el otro negocio');
    expect($this->actingAs($this->owner)->getJson("{$this->api}/agent/live?since=".urlencode($since))->json('chat'))->toBeNull();

    // El otro negocio sí ve el suyo, y el de este no.
    $mine = tryChat($this, $this->ws, 'Hola, ¿me das información?');
    $theirs = $this->actingAs($other)->getJson("/api/w/{$otherWs->publicId()}/onboarding/agent/live?since=".urlencode($since))->json('chat');
    expect($theirs['id'])->not->toBe($mine)
        ->and($theirs['messages'][0]['text'])->toBe('Hola desde el otro negocio');

    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing, true);
    $this->actingAs($marketing)->getJson("{$this->api}/agent/live")->assertForbidden();
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson("{$this->api}/agent/live")->assertForbidden();
});
