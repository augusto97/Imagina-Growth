<?php

use App\Domain\Capture\Listeners\TeamOptInInbound;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationTopic;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * 0.33.0 (K5, K12, K13; hub/CLAUDE.md §4): las condiciones de los chats, los filtros nuevos de Personas, el último
 * mensaje, «Guardar como grupo» y «Pedir permiso» solo ven lo del espacio de trabajo. Los chats, etiquetas, temas y
 * notas de otro negocio no cuentan, sus temas no se pueden elegir y su chat no se puede usar para pedir permiso.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->sent = FakeMessageDispatcher::install();
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $data = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $wa = ChannelAccount::query()->create([
                'workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WhatsApp',
                'status' => 'active', 'is_default' => true, 'external_id' => "11{$k}", 'identity' => '+57 300 0000000', 'config' => [],
            ]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => $k === 'a' ? 'Ana' : 'Beto', 'phone' => '+573001234567']);

            return compact('wa', 'contact');
        });
        $this->{$k} = compact('owner', 'ws') + $data;
    }
    // Solo el negocio B tiene un chat: con etiqueta, intención de compra, tema y nota.
    $b = $this->b;
    $this->bChat = app(CurrentWorkspace::class)->run($b['ws'], function () use ($b) {
        $chat = Conversation::query()->create(['workspace_id' => $b['ws']->id, 'contact_id' => $b['contact']->id, 'channel_account_id' => $b['wa']->id,
            'status' => 'open', 'ai_mode' => 'auto', 'labels' => ['vip'], 'intent' => 'purchase', 'last_inbound_at' => now(), 'window_expires_at' => now()->addDay()]);
        Message::query()->create(['workspace_id' => $b['ws']->id, 'contact_id' => $b['contact']->id, 'conversation_id' => $chat->id,
            'channel_account_id' => $b['wa']->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox',
            'status' => 'received', 'payload' => ['type' => 'text', 'text' => '¿Cuánto vale?']]);
        $topic = ConversationTopic::query()->create(['workspace_id' => $b['ws']->id, 'name' => 'Precios', 'slug' => 'precios']);
        DB::table('ai_conversation_scores')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $b['ws']->id, 'conversation_id' => $chat->id,
            'contact_id' => $b['contact']->id, 'latest' => true, 'score' => 5, 'resolution' => 'ai', 'sentiment' => 'neutral', 'topic_id' => $topic->id,
            'scored_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->bTopic = $topic->publicId();

        return $chat;
    });
});

function ctPreview(object $test, array $condition): int
{
    return (int) $test->actingAs($test->a['owner'])->postJson("/api/w/{$test->a['ws']->publicId()}/segments/preview",
        ['definition' => ['op' => 'and', 'conditions' => [['type' => 'chat'] + $condition]]])->assertOk()->json('count');
}

it('las condiciones de los chats no cuentan lo de otro negocio y sus temas no se pueden elegir', function () {
    expect(ctPreview($this, ['field' => 'wrote', 'channel' => 'any', 'operator' => 'ever']))->toBe(0)
        ->and(ctPreview($this, ['field' => 'label', 'operator' => 'contains_any', 'value' => ['vip']]))->toBe(0)
        ->and(ctPreview($this, ['field' => 'intent', 'operator' => 'in', 'value' => ['purchase']]))->toBe(0)
        ->and(ctPreview($this, ['field' => 'rating', 'operator' => 'gte', 'value' => 1]))->toBe(0)
        ->and(ctPreview($this, ['field' => 'wrote', 'channel' => 'any', 'operator' => 'never']))->toBe(1);
    $this->actingAs($this->a['owner'])->postJson("/api/w/{$this->a['ws']->publicId()}/segments/preview", ['definition' => ['op' => 'and', 'conditions' => [
        ['type' => 'chat', 'field' => 'topic', 'operator' => 'in', 'value' => [$this->bTopic]],
    ]]])->assertUnprocessable();
    $options = $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->a['ws']->publicId()}/segments/options")->assertOk();
    expect($options->json('chat_topics'))->toBe([])->and($options->json('chat_labels'))->not->toContain('vip');
});

it('Personas: «escribió en los últimos días», el último mensaje y «Guardar como grupo» solo ven lo suyo', function () {
    $list = fn (string $k, string $q = '') => $this->actingAs($this->{$k}['owner'])->getJson("/api/w/{$this->{$k}['ws']->publicId()}/contacts?{$q}")->assertOk();
    expect($list('a', 'wrote_days=30')->json('data'))->toBe([])
        ->and($list('a')->json('data.0.last_message'))->toBeNull()
        ->and($list('b', 'wrote_days=30')->json('data'))->toHaveCount(1)
        ->and($list('b')->json('data.0.last_message.channel'))->toBe('whatsapp');

    $saved = $this->actingAs($this->a['owner'])->postJson("/api/w/{$this->a['ws']->publicId()}/contacts/save-as-group", ['name' => 'Escribieron', 'wrote_days' => 30])
        ->assertCreated();
    $segment = DB::table('segments')->where('name', 'Escribieron')->sole();
    expect($segment->workspace_id)->toBe($this->a['ws']->id)->and($saved->json('segment.id'))->not->toBeNull();
    // Nadie guarda grupos en un espacio de trabajo que no es el suyo.
    $this->actingAs($this->a['owner'])->postJson("/api/w/{$this->b['ws']->publicId()}/contacts/save-as-group", ['name' => 'Intruso', 'wrote_days' => 30])
        ->assertNotFound();
});

it('«Pedir permiso» no usa ni ve el chat de otro negocio, y un toque con su chat no da consentimiento', function () {
    $a = $this->a;
    $api = "/api/w/{$a['ws']->publicId()}";
    $this->actingAs($a['owner'])->getJson("{$api}/inbox/conversations/{$this->bChat->publicId()}/whatsapp-optin")->assertNotFound();
    $this->actingAs($a['owner'])->postJson("{$api}/inbox/conversations/{$this->bChat->publicId()}/whatsapp-optin")->assertNotFound();
    $this->actingAs($a['owner'])->postJson("{$api}/contacts/{$this->b['contact']->publicId()}/whatsapp-optin")->assertNotFound();
    $this->actingAs($a['owner'])->getJson("{$api}/contacts/{$a['contact']->publicId()}/whatsapp-optin")->assertOk()->assertJsonPath('state', 'no_whatsapp');

    // B le pidió permiso a Beto; un mensaje en A con el botón del chat de B no hace nada.
    $this->actingAs($this->b['owner'])->postJson("/api/w/{$this->b['ws']->publicId()}/inbox/conversations/{$this->bChat->publicId()}/whatsapp-optin")->assertOk();
    $message = app(CurrentWorkspace::class)->run($a['ws'], fn () => Message::query()->create(['workspace_id' => $a['ws']->id, 'contact_id' => $a['contact']->id,
        'channel_account_id' => $a['wa']->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox',
        'status' => 'received', 'payload' => ['type' => 'interactive', 'text' => 'Sí, quiero', 'button_payload' => 'igr_optin:y:t'.$this->bChat->id]]));
    app(TeamOptInInbound::class)->handle(new InboundMessageReceived($a['ws']->id, $message->id, null, $a['contact']->id, false));

    expect(DB::table('contact_consents')->whereIn('contact_id', [$a['contact']->id, $this->b['contact']->id])->exists())->toBeFalse()
        ->and(DB::table('conversation_events')->where('kind', 'optin_answered')->exists())->toBeFalse()
        ->and(app(CurrentWorkspace::class)->run($this->b['ws'], fn () => ConversationEvent::query()->where('kind', 'optin_asked')->count()))->toBe(1);
});
