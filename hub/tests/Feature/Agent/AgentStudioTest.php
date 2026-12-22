<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\PromptBuilder;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * El estudio del agente con IA (0.10.0, inteligencia.md §6.7, modulos.md M11): personalidad, instrucciones propias,
 * habilidades, desempeño, «Corregir y enseñar» y el seguimiento automático cuando el cliente deja de responder.
 */
beforeEach(function () {
    // Miércoles 18 de noviembre de 2026, 10:00 a. m. en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['timezone' => 'America/Bogota'])->save();
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001']));
    $this->contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'last_name' => 'Ruiz', 'phone' => '+573001234567']));
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    $this->dispatcher = FakeMessageDispatcher::install();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
});

function studioSettings($test): array
{
    return $test->actingAs($test->owner)->getJson("{$test->api}/agent/settings")->assertOk()->json('settings');
}

function studioSave($test, array $patch)
{
    $s = studioSettings($test);
    $payload = array_replace(array_diff_key($s, array_flip(['scope', 'policies', 'updated_at'])), $patch);

    return $test->actingAs($test->owner)->putJson("{$test->api}/agent/settings", $payload);
}

/** Un chat en el que la IA respondió hace `$hoursAgo` horas y el cliente no volvió a escribir. */
function studioChatWaiting($test, int $hoursAgo, string $author = 'ai'): Conversation
{
    return ($test->in)(function () use ($test, $hoursAgo, $author) {
        // Un contacto por chat (una conversación por contacto y número).
        $n = $test->chats = ($test->chats ?? 0) + 1;
        $contact = $n === 1 ? $test->contact : Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => 'Cliente '.$n, 'phone' => '+5730012345'.str_pad((string) $n, 2, '0', STR_PAD_LEFT)]);
        // Sin una dirección a la que escribirle no hay seguimiento (0.73.0, `SendPolicy`).
        $contact->forceFill(['phone_bidx' => BlindIndex::phone($test->ws->id, '+5730012345'.str_pad((string) $n, 2, '0', STR_PAD_LEFT))])->save();
        $c = Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->account->id,
            'status' => 'open', 'ai_mode' => 'auto', 'opened_at' => now()->subHours($hoursAgo + 1)]);
        $in = new Message;
        $in->forceFill(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'conversation_id' => $c->id, 'channel_account_id' => $test->account->id,
            'channel' => 'whatsapp', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
            'payload' => ['type' => 'text', 'text' => '¿Cuánto vale el blanqueamiento?'], 'created_at' => now()->subHours($hoursAgo)->subMinute()])->save();
        $out = new Message;
        $out->forceFill(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'conversation_id' => $c->id, 'channel_account_id' => $test->account->id,
            'channel' => 'whatsapp', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'sent',
            'payload' => ['type' => 'text', 'text' => 'Está desde $650.000 con la valoración. ¿Te agendo?'], 'created_at' => now()->subHours($hoursAgo)])->save();
        ConversationEvent::record($test->ws->id, $c->id, 'message', $author === 'ai' ? 'ai' : $test->owner->id, ['message' => $out->publicId()]);
        $c->forceFill(['last_inbound_at' => now()->subHours($hoursAgo)->subMinute(), 'last_outbound_at' => now()->subHours($hoursAgo),
            'window_expires_at' => now()->subHours($hoursAgo)->addDay()])->save();

        return $c;
    });
}

it('guarda la personalidad, el avatar, las instrucciones, las habilidades y el seguimiento; lo inválido no', function () {
    $s = studioSettings($this);
    expect($s['personality'])->toBe(['style' => 'warm', 'address' => 'tu', 'emojis' => 'few', 'length' => 'short', 'greeting' => null])
        ->and($s['skills'])->toBe(array_fill_keys(array_keys(AgentSettings::SKILLS), true))
        ->and($s['follow_up'])->toBe(['enabled' => false, 'steps' => [4, 24, 72], 'team' => true, 'best_hour' => true, 'ask_permission' => true,
            'other_channels' => true, 'paid_templates' => false]);

    $res = studioSave($this, [
        'persona_name' => 'Sofía', 'avatar' => '👩‍⚕️',
        'personality' => ['style' => 'professional', 'address' => 'usted', 'emojis' => 'none', 'length' => 'normal', 'greeting' => '¡Hola! Bienvenido a Clínica Sonrisa'],
        'instructions' => 'Nunca prometas resultados médicos. Ofrece la valoración gratis.',
        'skills' => ['cart' => false, 'loyalty' => false],
        'follow_up' => ['enabled' => true, 'steps' => [8, 48], 'team' => false],
    ])->assertOk();
    expect($res->json('settings.personality.address'))->toBe('usted')->and($res->json('settings.avatar'))->toBe('👩‍⚕️')
        ->and($res->json('settings.skills.cart'))->toBeFalse()->and($res->json('settings.skills.products'))->toBeTrue()
        ->and($res->json('settings.follow_up'))->toBe(['enabled' => true, 'steps' => [8, 48], 'team' => false, 'best_hour' => true, 'ask_permission' => true,
            'other_channels' => true, 'paid_templates' => false])
        ->and($res->json('settings.instructions'))->toContain('valoración gratis');

    studioSave($this, ['avatar' => 'Robot'])->assertUnprocessable()->assertJsonValidationErrors('avatar');
    studioSave($this, ['instructions' => str_repeat('a', AgentSettings::INSTRUCTIONS_MAX + 1)])->assertUnprocessable()->assertJsonValidationErrors('instructions');
    studioSave($this, ['follow_up' => ['after_hours' => 3]])->assertUnprocessable()->assertJsonValidationErrors('follow_up.after_hours');
    studioSave($this, ['follow_up' => ['steps' => [4, 5]]])->assertUnprocessable()->assertJsonValidationErrors('follow_up.steps.1');
    studioSave($this, ['follow_up' => ['steps' => [1, 2, 4, 8, 12, 20]]])->assertUnprocessable()->assertJsonValidationErrors('follow_up.steps');
    studioSave($this, ['personality' => ['style' => 'grosero']])->assertUnprocessable()->assertJsonValidationErrors('personality.style');
    // Un agente del equipo no cambia los ajustes.
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $current = studioSettings($this);
    $this->actingAs($agent)->putJson("{$this->api}/agent/settings", $current)->assertForbidden();
});

it('las instrucciones del agente siguen la personalidad, las instrucciones propias y las habilidades prendidas', function () {
    $prompt = fn (array $tools = []) => ($this->in)(fn () => app(PromptBuilder::class)->system($this->ws, AgentSettings::current($this->ws->id), Channel::WhatsApp, $tools));
    $default = $prompt();
    expect($default)->toContain('tuteando')->toContain('Como mucho un emoji')->toContain('de 1 a 3 frases')->toContain('create_checkout_link')
        ->not->toContain('# Instrucciones del negocio');

    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update([
        'personality' => json_encode(['style' => 'professional', 'address' => 'usted', 'emojis' => 'none', 'length' => 'detailed', 'greeting' => 'Bienvenido a Clínica Sonrisa']),
        'instructions' => 'Nunca prometas resultados médicos.',
    ]));
    $tools = ['search_products', 'get_product', 'get_order_status', 'handoff_to_human'];
    $custom = $prompt($tools);
    expect($custom)->toContain('tratando a la persona de usted')->toContain('Sin emojis.')->toContain('hasta 6 frases')
        ->toContain('«Bienvenido a Clínica Sonrisa»')
        ->toContain("# Instrucciones del negocio\nSíguelas siempre")->toContain('Nunca prometas resultados médicos.')
        // Sin la habilidad de carritos: no se nombra la herramienta y la venta pasa al equipo.
        ->not->toContain('create_checkout_link')->toContain('No armas carritos ni cobras')
        ->toContain('consultas con get_order_status,')->not->toContain('get_loyalty_balance')
        // Las instrucciones propias van después de las reglas que no se rompen (mandan las reglas).
        ->and(strpos($custom, '# Instrucciones del negocio'))->toBeGreaterThan(strpos($custom, '# Reglas que no se rompen'));
    // Sin sangría de más en lo que se arma por partes.
    expect($custom)->not->toContain("\n        ");
});

it('las habilidades apagadas no se ofrecen al modelo; pasar a una persona siempre', function () {
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['skills' => json_encode(['products' => false, 'cart' => false, 'orders' => true, 'loyalty' => false, 'booking' => true, 'qualification' => true, 'knowledge' => true])]));
    $ai = FakeAiGateway::install()->reply('Hola, ¿en qué te ayudo?');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => 'Hola']]])->assertOk();
    $offered = $ai->requests[0]['tools'];
    expect($offered)->toContain('get_order_status')->toContain('handoff_to_human')
        ->not->toContain('search_products')->not->toContain('get_product')->not->toContain('create_checkout_link')->not->toContain('get_loyalty_balance');
});

it('el desempeño: chats atendidos, resueltos sin persona, motivos del traspaso, costo y lo que falta enseñarle', function () {
    $c1 = studioChatWaiting($this, 2);
    $c2 = studioChatWaiting($this, 3);
    ($this->in)(function () use ($c1, $c2) {
        AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $c1->id, 'mode' => 'auto', 'status' => 'replied', 'cost_usd' => 0.012, 'latency_ms' => 2400]);
        AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $c2->id, 'mode' => 'auto', 'status' => 'replied', 'cost_usd' => 0.008, 'latency_ms' => 1600, 'review_status' => 'wrong', 'flagged' => true]);
        AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $c2->id, 'mode' => 'auto', 'status' => 'handoff', 'handoff_reason' => 'upset']);
        AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => null, 'mode' => 'assist', 'status' => 'replied', 'is_test' => true]);
        ConversationEvent::record($this->ws->id, $c2->id, 'handoff', 'ai', ['reason' => 'upset']);
    });
    $res = $this->actingAs($this->owner)->getJson("{$this->api}/agent/performance?days=30")->assertOk();
    expect($res->json())->toMatchArray(['days' => 30, 'conversations' => 2, 'resolved_alone' => 1, 'resolved_rate' => 0.5, 'handoffs' => 1, 'replies' => 2, 'avg_latency_ms' => 2000])
        ->and($res->json('handoff_reasons'))->toBe([['reason' => 'upset', 'count' => 1]])
        ->and($res->json('cost_usd'))->toEqual(0.02)
        ->and($res->json('reviews.wrong'))->toBe(1);
    // Quien no administra la bandeja no ve el costo.
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    expect($this->actingAs($agent)->getJson("{$this->api}/agent/performance")->assertOk()->json('cost_usd'))->toBeNull();
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/performance?days=12")->assertUnprocessable();
});

it('«Corregir y enseñar»: la respuesta correcta queda en «Lo que sabe» como pregunta frecuente', function () {
    $c = studioChatWaiting($this, 1);
    $turn = ($this->in)(function () use ($c) {
        $inbound = Message::query()->where('conversation_id', $c->id)->where('direction', 'in')->firstOrFail();

        return AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $c->id, 'inbound_message_id' => $inbound->id, 'mode' => 'auto', 'status' => 'replied']);
    });
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/agent/turns/{$turn->publicId()}")->assertOk();
    expect($detail->json('customer_text'))->toBe('¿Cuánto vale el blanqueamiento?')->and($detail->json('taught_source'))->toBeNull();

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/turns/{$turn->publicId()}/teach", ['answer' => ''])->assertUnprocessable();
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/turns/{$turn->publicId()}/teach", [
        'answer' => 'El blanqueamiento en consultorio vale $650.000 e incluye la valoración.',
    ])->assertCreated();
    expect($res->json('review_status'))->toBe('wrong')->and($res->json('source.question'))->toBe('¿Cuánto vale el blanqueamiento?');
    $source = ($this->in)(fn () => KnowledgeSource::query()->where('kind', 'faq')->sole());
    expect($source->publicId())->toBe($res->json('source.id'))
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/agent/turns/{$turn->publicId()}")->json('taught_source'))->toBe($source->publicId());
    // Solo quien administra la bandeja enseña.
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->postJson("{$this->api}/agent/turns/{$turn->publicId()}/teach", ['answer' => 'x'])->assertForbidden();
});

it('seguimiento: retoma el chat cuando el cliente deja de responder, una vez y de día; si ya terminó, no escribe', function () {
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['follow_up' => json_encode(['enabled' => true, 'after_hours' => 4, 'max' => 1])]));
    $c = studioChatWaiting($this, 5);
    $ai = FakeAiGateway::install()->reply('Ana, ¿pudiste pensarlo? Si quieres te muestro los horarios de esta semana.');

    $this->artisan('igr:agent:follow-ups')->assertSuccessful();
    $sent = $this->dispatcher->to($this->contact->id);
    expect($sent)->toHaveCount(1)->and($sent[0]->context['text'])->toContain('pudiste pensarlo')
        ->and(($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', 'follow_up')->count()))->toBe(1);
    // El modelo recibió la nota del sistema como último mensaje, no como algo que escribió el cliente.
    $last = collect($ai->requests[0]['request']->messages)->last();
    expect(json_encode($last, JSON_UNESCAPED_UNICODE))->toContain('Nota del sistema, no la escribió el cliente');

    // Ya hizo su seguimiento: no insiste.
    $this->travel(5)->hours();
    $this->artisan('igr:agent:follow-ups')->assertSuccessful();
    expect($this->dispatcher->to($this->contact->id))->toHaveCount(1);
});

it('seguimiento: no de noche, no si escribió alguien del equipo, no con la IA en pausa; OMITIR no envía', function () {
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['follow_up' => json_encode(['enabled' => true, 'after_hours' => 4, 'max' => 2])]));
    $team = studioChatWaiting($this, 5, 'team');
    FakeAiGateway::install()->reply('No debería salir');
    $this->artisan('igr:agent:follow-ups')->assertSuccessful();
    expect($this->dispatcher->dispatched)->toBe([]);

    ($this->in)(fn () => $team->forceFill(['status' => 'closed'])->save());
    $c = studioChatWaiting($this, 5);
    // De noche (22:00 en Bogotá), nada.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 22:00:00', 'America/Bogota'));
    ($this->in)(fn () => $c->forceFill(['last_inbound_at' => now()->subHours(6), 'last_outbound_at' => now()->subHours(5), 'window_expires_at' => now()->addHours(18)])->save());
    $this->artisan('igr:agent:follow-ups')->assertSuccessful();
    expect($this->dispatcher->dispatched)->toBe([]);

    // De día, el modelo decide que la conversación ya terminó: no envía y el turno queda omitido.
    $this->travelTo(CarbonImmutable::parse('2026-11-19 09:00:00', 'America/Bogota'));
    ($this->in)(fn () => $c->forceFill(['last_inbound_at' => now()->subHours(6), 'last_outbound_at' => now()->subHours(5), 'window_expires_at' => now()->addHours(18)])->save());
    FakeAiGateway::install()->reply('OMITIR');
    $this->artisan('igr:agent:follow-ups')->assertSuccessful();
    expect($this->dispatcher->dispatched)->toBe([])
        ->and(($this->in)(fn () => AgentTurn::query()->where('conversation_id', $c->id)->value('status')))->toBe('skipped');

    // Con la IA en pausa (el equipo tomó el chat), nada.
    ($this->in)(fn () => $c->forceFill(['ai_hold' => 'team', 'ai_mode' => 'off'])->save());
    $this->travel(1)->hours();
    $this->artisan('igr:agent:follow-ups')->assertSuccessful();
    expect($this->dispatcher->dispatched)->toBe([]);
});

it('seguimiento en la ventana gratis de un anuncio: pasadas las 24 h sale con la plantilla de reactivación, solo con permiso', function () {
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['follow_up' => json_encode(['enabled' => true, 'after_hours' => 4, 'max' => 1])]));
    $c = studioChatWaiting($this, 5);
    // Llegó de un anuncio hace 30 h y le respondieron a tiempo: la ventana gratis sigue 42 h más, la de 24 h ya cerró.
    ($this->in)(fn () => $c->forceFill(['last_inbound_at' => now()->subHours(30), 'window_expires_at' => now()->subHours(6),
        'ad_entry_at' => now()->subHours(30), 'ad_free_until' => now()->addHours(42)])->save());
    $ai = FakeAiGateway::install()->reply("Ana, ¿pudiste pensarlo?\nEsta semana hay horarios libres.");

    // Sin la plantilla de reactivación aprobada no hay por dónde: no se llama a la IA.
    $this->artisan('igr:agent:follow-ups')->assertSuccessful();
    expect($this->dispatcher->dispatched)->toBe([])->and($ai->requests)->toBe([]);

    $template = strtoupper((string) Str::ulid());
    $waId = strtoupper((string) Str::ulid());
    DB::table('wa_templates')->insert(['id' => $waId, 'workspace_id' => $this->ws->id, 'channel_account_id' => $this->account->id,
        'name' => 'reactivacion', 'language' => 'es_CO', 'category' => 'MARKETING', 'status' => 'APPROVED', 'components' => '[]', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('templates')->insert(['id' => $template, 'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'name' => 'reactivacion',
        'category' => 'marketing', 'library_key' => 'wa_reactivation', 'status' => 'ready', 'wa_template_id' => $waId, 'created_at' => now(), 'updated_at' => now()]);

    // Con la plantilla pero sin permiso de marketing por WhatsApp: tampoco gasta la llamada.
    $this->artisan('igr:agent:follow-ups')->assertSuccessful();
    expect($this->dispatcher->dispatched)->toBe([])->and($ai->requests)->toBe([]);

    // Lo intentó sin permiso: el comando no vuelve a ese chat en 6 h (`agent-follow-up:`); aquí se limpia para seguir.
    Cache::flush();
    ($this->in)(fn () => $this->contact->forceFill(['phone_bidx' => BlindIndex::phone($this->ws->id, '+573001234567')])->save());
    DB::table('contact_consents')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id,
        'contact_id' => $this->contact->id, 'channel' => 'whatsapp', 'purpose' => 'marketing', 'status' => 'granted', 'source' => 'checkout',
        'granted_at' => now()->subDay(), 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
    $this->artisan('igr:agent:follow-ups')->assertSuccessful();
    $sent = $this->dispatcher->to($this->contact->id);
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->templateId)->toBe($template)
        ->and($sent[0]->kind->value)->toBe('marketing')
        ->and($sent[0]->context['reactivacion']['mensaje'])->toBe('Ana, ¿pudiste pensarlo? Esta semana hay horarios libres.')
        ->and(json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('una sola línea');

    // Pasada la ventana gratis, nada.
    ($this->in)(fn () => $c->forceFill(['ad_free_until' => now()->subMinute()])->save());
    ($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', 'follow_up')->delete());
    Cache::flush();
    $this->artisan('igr:agent:follow-ups')->assertSuccessful();
    expect($this->dispatcher->to($this->contact->id))->toHaveCount(1);
});
