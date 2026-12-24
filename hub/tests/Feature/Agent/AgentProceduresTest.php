<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Actions\DraftAgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Actions\ReviewInstructions;
use App\Domain\Intelligence\Ai\Agent\Jobs\SuggestAgentProcedures;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\AgentVersion;
use App\Domain\Intelligence\Ai\Agent\Queries\ProcedureStats;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConditions;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\ProcedureTemplates;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

/*
 * Lote 0.17.0 «Procedimientos» (inteligencia.md §6.14): instrucciones por secciones con condición, procedimientos que el
 * agente abre con open_procedure («Cuando… / Haz… / Cuidado con…»), plantillas por tipo de negocio, procedimientos que
 * redacta la IA desde los chats (a «Por revisar»), lo que logró cada uno y el borrador que se publica con versión.
 */

beforeEach(function () {
    // Miércoles a las 10:00 en Bogotá: dentro del horario.
    $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00:00', 'UTC'));
    Cache::flush();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'profile' => ['about' => 'Tienda de ropa en Medellín.', 'returns' => 'Cambios dentro de 30 días con la etiqueta.'],
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
});

/** @param  array<string, mixed>  $extra */
function procedureBody(array $extra = []): array
{
    return $extra + [
        'name' => 'Devoluciones', 'key' => 'devoluciones',
        'trigger' => 'El cliente quiere devolver o cambiar un producto.',
        'steps' => "1. Pide el número del pedido.\n2. Revisa el pedido con get_order_status.\n3. Explica que tiene 30 días con la etiqueta.",
        'cautions' => 'No prometas el reembolso antes de revisar el pedido.',
        'handoff' => 'Si el producto llegó dañado, pasa el chat a una persona.',
        'tools' => ['get_order_status'], 'status' => 'active',
    ];
}

/** El texto que el agente recibe con el último mensaje: el contexto del turno (nunca va en el system). */
function procedureTurnText(array $request): string
{
    $messages = $request['request']->messages;
    $last = $messages[count($messages) - 1];

    return collect(is_array($last['content']) ? $last['content'] : [['text' => $last['content']]])->pluck('text')->implode("\n");
}

function procedureSandbox($test, string $text = 'Quiero devolver una camisa', array $extra = []): array
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => $text]]] + $extra)->assertOk()->json();
}

function procedureChat($test): Conversation
{
    return ($test->in)(function () use ($test) {
        $account = ChannelAccount::query()->create(['workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001', 'config' => ['phone_number_id' => '1001', 'access_token' => 'EAAG-prueba']]);
        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => 'Laura', 'phone' => '+573001112233']);

        return Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
            'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]);
    });
}

/** @param  array<string, mixed>  $payload */
function procedureMessage($test, Conversation $c, string $direction, array $payload): Message
{
    return ($test->in)(fn () => Message::query()->create([
        'workspace_id' => $test->ws->id, 'contact_id' => $c->contact_id, 'channel_account_id' => $c->channel_account_id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'provider_message_id' => 'wamid.'.uniqid(), 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox',
        'status' => $direction === 'in' ? 'received' : 'sent', 'payload' => ['type' => 'text'] + $payload, 'conversation_id' => $c->id,
    ]));
}

it('las instrucciones van por secciones con su título y su condición, con un tope entre todas', function () {
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", ['enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'instruction_sections' => [
            ['key' => 'tono', 'title' => 'Tono y estilo', 'body' => 'Habla cercano y con buen humor.'],
            ['key' => 'fuera', 'title' => 'Fuera del horario', 'body' => 'Di que mañana a primera hora un asesor confirma el pedido.', 'conditions' => ['hours' => 'closed']],
            ['key' => 'anuncios', 'title' => 'Quienes vienen de un anuncio', 'body' => 'Pregunta qué producto del anuncio le gustó.', 'conditions' => ['source' => 'ad']],
        ]])->assertOk()->assertJsonPath('settings.instruction_sections.1.conditions.hours', 'closed');

    $settings = ($this->in)(fn () => AgentSettings::current($this->ws->id));
    expect($settings->instructions)->toContain('## Fuera del horario (Solo fuera del horario de atención)')
        ->and($settings->instructionsLength())->toBe(mb_strlen('Habla cercano y con buen humor.Di que mañana a primera hora un asesor confirma el pedido.Pregunta qué producto del anuncio le gustó.'));

    $ai = FakeAiGateway::install()->reply('Claro, te ayudo.');
    procedureSandbox($this, 'Hola');
    $system = $ai->requests[0]['request']->system;
    $context = procedureTurnText($ai->requests[0]);
    expect($system)->toContain('# Instrucciones del negocio')->toContain('## Tono y estilo')
        ->toContain('## Quienes vienen de un anuncio (Solo con quienes llegan de un anuncio)')
        // Lo que aplica ahora va en el contexto del turno, no en el system (que sigue en caché).
        ->and($context)->toContain('Situación: dentro del horario de atención')
        ->toContain('no aplican ahora (no las sigas en este mensaje): «Fuera del horario» (instrucciones), «Quienes vienen de un anuncio» (instrucciones)');

    // La prueba puede fijar la situación: fuera del horario y llegando de un anuncio.
    $ai = FakeAiGateway::install()->reply('Claro.');
    procedureSandbox($this, 'Hola', ['situation' => ['hours' => 'closed', 'source' => 'ad']]);
    expect(procedureTurnText($ai->requests[0]))
        ->toContain('aplican ahora: «Fuera del horario» (instrucciones), «Quienes vienen de un anuncio» (instrucciones)');

    $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", ['enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'instruction_sections' => array_map(fn ($i) => ['key' => "s{$i}", 'title' => "S{$i}", 'body' => str_repeat('a', 2900)], range(1, 3))])
        ->assertStatus(422)->assertJsonValidationErrors('instruction_sections');
});

it('las instrucciones de antes siguen sirviendo: son la primera sección', function () {
    ($this->in)(fn () => AgentSettings::query()->where('workspace_id', $this->ws->id)->update(['instructions' => 'Nunca ofrezcas envío gratis.']));

    $settings = $this->actingAs($this->owner)->getJson("{$this->api}/agent/settings")->assertOk()->json('settings');
    expect($settings['instruction_sections'])->toHaveCount(1)
        ->and($settings['instruction_sections'][0])->toMatchArray(['key' => 'general', 'body' => 'Nunca ofrezcas envío gratis.']);

    // Una pantalla de antes que manda el mismo texto no toca las secciones.
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", ['enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'instructions' => 'Nunca ofrezcas envío gratis.'])->assertOk();
    expect(($this->in)(fn () => AgentSettings::current($this->ws->id)->instructions))->toBe('Nunca ofrezcas envío gratis.');
});

it('un procedimiento se edita en el borrador; el agente lo usa al publicar y lo abre con open_procedure', function () {
    $created = $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures", procedureBody())->assertCreated()->json('procedure');
    expect($created)->toMatchArray(['key' => 'devoluciones', 'status' => 'active', 'published' => false, 'pending' => 'added']);

    // Lo publicado todavía no lo tiene: el agente de los chats no lo ve.
    expect(($this->in)(fn () => AgentConfig::published($this->ws->id)->procedures))->toBe([])
        ->and(($this->in)(fn () => AgentConfig::draft($this->ws->id)->procedures))->toHaveCount(1);
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/config")->assertOk()
        ->assertJsonPath('draft.pending', 1)->assertJsonPath('changes.0.kind', 'procedure')->assertJsonPath('changes.0.change', 'added');

    // «Pruébalo» usa el borrador; con «Probar lo publicado», no lo tiene.
    $ai = FakeAiGateway::install()->callTool('open_procedure', ['key' => 'devoluciones'])->reply('Claro, ¿me das el número del pedido?');
    $reply = procedureSandbox($this);
    $output = $ai->requests[0]['tools'];
    expect($output)->toContain('open_procedure')
        ->and($ai->requests[0]['request']->system)->toContain('# Procedimientos del negocio (open_procedure)')
        ->toContain('- devoluciones · Devoluciones: El cliente quiere devolver o cambiar un producto.')
        ->not->toContain('Pide el número del pedido')
        ->and($reply['procedures'][0])->toMatchArray(['key' => 'devoluciones', 'name' => 'Devoluciones', 'id' => $created['id']])
        ->and(json_decode($reply['tool_calls'][0]['output'], true))->toMatchArray(['found' => true, 'cautions' => 'No prometas el reembolso antes de revisar el pedido.']);
    $ai = FakeAiGateway::install()->reply('Hola.');
    procedureSandbox($this, 'Quiero devolver', ['config' => 'published']);
    expect($ai->requests[0]['tools'])->not->toContain('open_procedure');

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/publish")->assertOk()->assertJsonPath('version.number', 1)->assertJsonPath('draft.pending', 0);
    $published = ($this->in)(fn () => AgentConfig::published($this->ws->id)->procedures);
    expect($published)->toHaveCount(1)->and($published[0]->steps)->toContain('Pide el número del pedido');

    // Las versiones: la 0 (como estaba antes) y la 1, con la foto completa y serializable.
    $versions = ($this->in)(fn () => AgentVersion::query()->orderBy('number')->get());
    expect($versions->pluck('number')->all())->toBe([0, 1])
        ->and($versions[0]->snapshot['procedures'])->toBe([])
        ->and($versions[1]->snapshot['procedures'][0])->toMatchArray(['key' => 'devoluciones', 'status' => 'active'])
        ->and($versions[1]->snapshot['settings']['profile']['returns'])->toBe('Cambios dentro de 30 días con la etiqueta.')
        ->and(json_decode((string) json_encode($versions[1]->snapshot), true))->toBe($versions[1]->snapshot)
        ->and($versions[1]->changes[0])->toMatchArray(['kind' => 'procedure', 'change' => 'added']);

    // Cambiarlo no toca lo publicado hasta publicar otra vez.
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/procedures/{$created['id']}", ['steps' => '1. Pide el pedido y la foto del producto.'])
        ->assertOk()->assertJsonPath('procedure.pending', 'changed');
    expect(($this->in)(fn () => AgentConfig::published($this->ws->id)->procedures[0]->steps))->toContain('Pide el número del pedido');
});

it('«Descartar cambios» vuelve a lo publicado y borrar uno publicado espera a «Publicar»', function () {
    $id = $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures", procedureBody())->assertCreated()->json('procedure.id');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/publish")->assertOk();

    $this->actingAs($this->owner)->putJson("{$this->api}/agent/procedures/{$id}", ['name' => 'Cambios y devoluciones'])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures", procedureBody(['name' => 'Envíos', 'key' => 'envios']))->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/discard")->assertOk()->assertJsonPath('discarded', 2)->assertJsonPath('draft.pending', 0);
    expect(($this->in)(fn () => AgentProcedure::query()->pluck('name')->all()))->toBe(['Devoluciones']);

    $this->actingAs($this->owner)->deleteJson("{$this->api}/agent/procedures/{$id}")->assertOk()->assertJsonPath('procedure.pending', 'removed');
    expect(($this->in)(fn () => AgentConfig::published($this->ws->id)->procedures))->toHaveCount(1);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures/{$id}/restore")->assertOk()->assertJsonPath('procedure.pending', null);
    $this->actingAs($this->owner)->deleteJson("{$this->api}/agent/procedures/{$id}")->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/publish")->assertOk()->assertJsonPath('version.number', 2);
    expect(($this->in)(fn () => AgentProcedure::query()->count()))->toBe(0);

    // Sin cambios no hay nada que publicar.
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/publish")->assertStatus(422);
});

it('«Cómo atiende», las instrucciones y la ficha se editan en borrador; encender y el modo se guardan al instante', function () {
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", ['draft' => true, 'enabled' => false, 'default_mode' => 'assist', 'max_steps' => 6,
        'personality' => ['style' => 'direct'], 'instruction_sections' => [['key' => 'tono', 'title' => 'Tono', 'body' => 'Habla corto y directo.']]])
        ->assertOk()->assertJsonPath('settings.personality.style', 'direct')->assertJsonPath('draft.pending', 2);
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/knowledge/profile", ['draft' => true,
        'profile' => ['about' => 'Tienda de ropa en Medellín.', 'returns' => 'Cambios dentro de 15 días con la etiqueta.']])->assertOk()->assertJsonPath('draft.pending', 3);

    $published = ($this->in)(fn () => AgentSettings::current($this->ws->id));
    expect($published->enabled)->toBeFalse()->and($published->default_mode)->toBe('assist')
        ->and($published->personalityRules()['style'])->toBe('warm')
        ->and($published->instructionSections())->toBe([])
        ->and($published->profileTexts()['returns'])->toBe('Cambios dentro de 30 días con la etiqueta.');
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/settings")->assertJsonPath('settings.personality.style', 'warm');
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/settings?view=draft")->assertJsonPath('settings.personality.style', 'direct');
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/knowledge?view=draft")->assertOk();

    $changes = $this->actingAs($this->owner)->getJson("{$this->api}/agent/config")->assertOk()->json('changes');
    expect(collect($changes)->map(fn ($c) => $c['kind'].':'.$c['key'])->all())->toBe(['setting:personality', 'section:tono', 'profile:returns'])
        ->and($changes[0])->toMatchArray(['fields' => ['style'], 'before' => ['style' => 'warm'], 'after' => ['style' => 'direct']])
        ->and($changes[2])->toMatchArray(['before' => 'Cambios dentro de 30 días con la etiqueta.', 'after' => 'Cambios dentro de 15 días con la etiqueta.']);

    // «Pruébalo» con el borrador lleva la sección nueva; lo publicado no.
    $ai = FakeAiGateway::install()->reply('Hola.')->reply('Hola.');
    procedureSandbox($this, 'Hola');
    procedureSandbox($this, 'Hola', ['config' => 'published']);
    expect($ai->requests[0]['request']->system)->toContain('Habla corto y directo.')->toContain('15 días')
        ->and($ai->requests[1]['request']->system)->not->toContain('Habla corto y directo.')->toContain('30 días');

    // Volver al valor publicado lo saca del borrador.
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", ['draft' => true, 'enabled' => false, 'default_mode' => 'assist', 'max_steps' => 6,
        'personality' => ['style' => 'warm']])->assertOk()->assertJsonPath('draft.pending', 2);

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/publish")->assertOk();
    $published = ($this->in)(fn () => AgentSettings::current($this->ws->id));
    expect($published->instructionSections()[0]['body'])->toBe('Habla corto y directo.')
        ->and($published->instructions)->toContain('Habla corto y directo.')
        ->and($published->profileTexts()['returns'])->toBe('Cambios dentro de 15 días con la etiqueta.')
        ->and($published->draft)->toBeNull();
});

it('lo aprobado en «Por revisar» se publica directo y también queda en el borrador', function () {
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/knowledge/profile", ['draft' => true,
        'profile' => ['about' => 'Tienda de ropa en Medellín y Envigado.', 'returns' => 'Cambios dentro de 30 días con la etiqueta.']])->assertOk();

    // Una respuesta del dueño a una pregunta del agente cambia la ficha publicada.
    ($this->in)(function () {
        $settings = AgentSettings::current($this->ws->id);
        $before = $settings->profileTexts();
        $sections = $settings->instructionSections();
        $settings->profile = ['about' => 'Tienda de ropa en Medellín.', 'returns' => 'Cambios dentro de 30 días con la etiqueta.', 'shipping' => 'Envíos a todo el país.'];
        AgentConfig::carryToDraft($settings, $before, $sections);
        $settings->save();
    });

    $draft = ($this->in)(fn () => AgentConfig::draft($this->ws->id)->settings->profileTexts());
    expect($draft)->toMatchArray(['about' => 'Tienda de ropa en Medellín y Envigado.', 'shipping' => 'Envíos a todo el país.']);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/publish")->assertOk();
    expect(($this->in)(fn () => AgentSettings::current($this->ws->id)->profileTexts()))
        ->toMatchArray(['about' => 'Tienda de ropa en Medellín y Envigado.', 'shipping' => 'Envíos a todo el país.']);
});

it('lo aprobado se suma a lo que esa parte de la ficha tenía esperando en el borrador (0.89.0)', function () {
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/knowledge/profile", ['draft' => true, 'profile' => ['shipping' => 'Entregamos en dos días.', 'returns' => 'Cambios en 30 días.']])->assertOk();
    $carry = fn (array $profile) => ($this->in)(function () use ($profile) {
        $settings = AgentSettings::current($this->ws->id);
        $before = $settings->profileTexts();
        $settings->profile = $profile + $before;
        AgentConfig::carryToDraft($settings, $before, $settings->instructionSections());
        $settings->save();
    });
    $draft = fn (): array => ($this->in)(fn () => AgentConfig::draft($this->ws->id)->settings->profileTexts());

    $carry(['shipping' => 'El envío es gratis en la ciudad.']);
    expect($draft()['shipping'])->toBe("Entregamos en dos días.\nEl envío es gratis en la ciudad.");
    // Otra respuesta, y la misma otra vez: se suma una sola vez.
    $carry(['shipping' => "El envío es gratis en la ciudad.\nTambién a pueblos."]);
    $carry(['shipping' => "El envío es gratis en la ciudad.\nTambién a pueblos.\n"]);
    expect($draft()['shipping'])->toBe("Entregamos en dos días.\nEl envío es gratis en la ciudad.\nTambién a pueblos.");
    // Si lo publicado se reescribe entero, manda lo nuevo, como antes.
    $carry(['shipping' => 'Solo recogida en tienda.']);
    expect($draft()['shipping'])->toBe('Solo recogida en tienda.');
});

it('las plantillas del tipo de negocio llegan apagadas y no se activan con algo entre corchetes', function () {
    $templates = $this->actingAs($this->owner)->getJson("{$this->api}/agent/procedures/templates")->assertOk()->json('templates');
    expect(collect($templates)->pluck('key')->all())->toContain('devoluciones', 'agendar')
        ->and(collect($templates)->firstWhere('key', 'devoluciones'))->toHaveKeys(['trigger', 'steps', 'cautions', 'handoff', 'placeholders']);

    $p = $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures/from-template", ['template' => 'devoluciones'])->assertCreated()->json('procedure');
    expect($p)->toMatchArray(['status' => 'off', 'origin' => 'template', 'template_key' => 'devoluciones'])
        ->and($p['placeholders'])->toContain('[días]');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures/{$p['id']}/status", ['status' => 'active'])
        ->assertStatus(422)->assertJsonValidationErrors('status');
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/procedures/templates")->assertJsonPath('templates.0.added', true);

    // Lo regional: en México, contraentrega es «pago contra entrega» y la transferencia va por SPEI.
    App::setLocale('es_MX');
    expect(ProcedureTemplates::find('contraentrega')['name'])->toBe('Pago contra entrega')
        ->and(ProcedureTemplates::find('transferencia')['steps'])->toContain('CLABE')
        ->and(ProcedureTemplates::find('devoluciones')['cautions'])->not->toBe('');
});

it('la IA convierte un chat en procedimiento sin datos personales y queda en «Por revisar» hasta aprobarlo', function () {
    $chat = procedureChat($this);
    procedureMessage($this, $chat, 'in', ['text' => 'Hola, soy Laura, quiero pagar contraentrega. Mi cel es 300 111 2233']);
    procedureMessage($this, $chat, 'out', ['text' => 'Claro Laura, en Medellín el recargo es $8.000. ¿Me pasas tu dirección?']);
    $ai = FakeAiGateway::install()->replyJson(['procedimientos' => [[
        'nombre' => 'Pago contraentrega', 'clave' => 'contraentrega', 'cuando' => 'El cliente quiere pagar cuando le llegue.',
        'haz' => "1. Confirma que en Medellín el recargo es $8.000.\n2. Pide la dirección y el celular [teléfono].", 'cuidado_con' => 'No ofrezcas contraentrega fuera de [ciudades].',
        'pasar_a_persona' => 'Cuando confirme el pedido.', 'ejemplo' => '¿Puedo pagar cuando me llegue?', 'herramientas' => ['get_order_status', 'borrar_todo'],
    ]]]);

    $p = $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures/from-chat", ['conversation' => $chat->publicId()])->assertCreated()->json('procedure');
    $prompt = $ai->requests[0]['request']->messages[0]['content'];
    expect($prompt)->toContain('Cliente: Hola, soy [cliente], quiero pagar contraentrega')->not->toContain('300 111 2233')->not->toContain('Laura')
        ->and($p)->toMatchArray(['origin' => 'ai', 'status' => 'off', 'reviewed' => false, 'tools' => ['get_order_status']]);

    // No está en la lista del estudio ni en lo que falta publicar: espera en «Por revisar».
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/procedures")->assertJsonPath('procedures', [])->assertJsonPath('suggestions', 1);
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/procedures/suggestions")->assertJsonCount(1, 'suggestions');
    expect(($this->in)(fn () => AgentConfig::changes($this->ws->id)))->toBe([]);

    // Aprobarla con lo que falta completado la publica en el momento.
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures/{$p['id']}/accept", [
        'steps' => "1. Confirma que en Medellín el recargo es $8.000.\n2. Pide la dirección y el celular.", 'cautions' => 'No ofrezcas contraentrega fuera de Medellín.',
    ])->assertOk()->assertJsonPath('procedure.status', 'active')->assertJsonPath('procedure.live', true);
    expect(($this->in)(fn () => AgentConfig::published($this->ws->id)->procedures))->toHaveCount(1);

    // Una cifra que no está en el chat ni en la ficha: esa propuesta se descarta.
    FakeAiGateway::install()->replyJson(['procedimientos' => [[
        'nombre' => 'Envíos', 'clave' => 'envios', 'cuando' => 'Pregunta por el envío.', 'haz' => '1. Dile que el envío vale $25.000.', 'cuidado_con' => '',
        'pasar_a_persona' => '', 'ejemplo' => '', 'herramientas' => [],
    ]]]);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures/from-chat", ['conversation' => $chat->publicId()])
        ->assertStatus(422)->assertJsonValidationErrors('conversation');
});

it('«Sugerir procedimientos desde mis chats» corre en cola y deja las propuestas en «Por revisar»', function () {
    Queue::fake();
    FakeAiGateway::install();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures/suggest")->assertStatus(202);
    Queue::assertPushed(SuggestAgentProcedures::class);
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/procedures")->assertJsonPath('suggesting', true);

    $chat = procedureChat($this);
    procedureMessage($this, $chat, 'in', ['text' => '¿Hacen envíos a Cali?']);
    procedureMessage($this, $chat, 'out', ['text' => 'Sí, llega en 3 días hábiles.']);
    FakeAiGateway::install()->replyJson(['procedimientos' => [[
        'nombre' => 'Envíos a otras ciudades', 'clave' => 'envios', 'cuando' => 'Preguntan si envían a su ciudad.', 'haz' => '1. Dile que llega en 3 días hábiles.',
        'cuidado_con' => 'No prometas fechas exactas.', 'pasar_a_persona' => '', 'ejemplo' => '¿Envían a Cali?', 'herramientas' => [],
    ]]]);
    (new SuggestAgentProcedures($this->ws->id, $this->owner->id))->handle(app(DraftAgentProcedure::class));

    $this->actingAs($this->owner)->getJson("{$this->api}/agent/procedures/suggestions")->assertJsonCount(1, 'suggestions')
        ->assertJsonPath('suggestions.0.name', 'Envíos a otras ciudades')->assertJsonPath('suggesting', false)->assertJsonPath('suggest_result.count', 1);
});

it('cada procedimiento muestra sus chats, traspasos y ventas, sin contar la prueba', function () {
    $chat = procedureChat($this);
    ($this->in)(function () use ($chat) {
        $base = ['workspace_id' => $this->ws->id, 'conversation_id' => $chat->id, 'mode' => 'auto', 'is_test' => false];
        AgentTurn::query()->create($base + ['status' => 'replied', 'validation' => ['procedures' => [['id' => 'apr_x', 'key' => 'devoluciones', 'name' => 'Devoluciones']]]]);
        AgentTurn::query()->create($base + ['status' => 'handoff', 'handoff_reason' => 'Llegó dañado']);
        AgentTurn::query()->create(['is_test' => true, 'conversation_id' => null] + $base + ['status' => 'replied', 'validation' => ['procedures' => [['key' => 'devoluciones']]]]);
    });

    $stats = ($this->in)(fn () => ProcedureStats::for($this->ws->id));
    expect($stats['devoluciones'])->toMatchArray(['chats' => 1, 'handoffs' => 1, 'orders' => 0]);

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures", procedureBody())->assertCreated();
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/procedures")->assertOk()->assertJsonPath('procedures.0.stats.chats', 1);
    // «Desempeño» dice cuáles usó más, con su nombre.
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/performance")->assertOk()
        ->assertJsonPath('procedures.0', ['key' => 'devoluciones', 'name' => 'Devoluciones', 'chats' => 1, 'handoffs' => 1, 'orders' => 0, 'revenue' => '0.00']);
});

it('la condición «solo quienes llegan de un anuncio» mira el clic a WhatsApp del chat', function () {
    $chat = procedureChat($this);
    $fromAd = fn (Conversation $c) => ($this->in)(fn () => AgentConditions::cameFromAd($c));
    expect($fromAd($chat))->toBeFalse();
    procedureMessage($this, $chat, 'in', ['text' => 'Hola, vi el anuncio', 'ctwa_clid' => 'ARAkLmn']);
    expect($fromAd($chat))->toBeTrue()
        ->and(AgentConditions::describe(['source' => 'ad', 'hours' => 'open']))->toBe('Solo dentro del horario de atención y con quienes llegan de un anuncio')
        ->and(AgentConditions::matches(['source' => 'ad'], ['hours' => 'open', 'channel' => 'whatsapp', 'customer' => 'new', 'source' => 'other']))->toBeFalse();

    // Una respuesta a una historia de Instagram no es un anuncio; uno de hace más de 7 días ya no cuenta.
    $story = procedureChat($this);
    procedureMessage($this, $story, 'in', ['text' => 'Lindo', 'referral_source' => 'story']);
    expect($fromAd($story))->toBeFalse();
    $this->travel(8)->days();
    expect($fromAd($chat))->toBeFalse();
});

it('«Revisar» las instrucciones marca lo roto y lo que choca con lo que ya sabe', function () {
    FakeAiGateway::install()->replyJson(['choques' => []]);
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", ['draft' => true, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'instruction_sections' => [
            ['key' => 'pagos', 'title' => 'Pagos', 'body' => 'Recibimos pagos por [medios de pago] y transferencia.'],
            ['key' => 'corta', 'title' => 'Corta', 'body' => 'Sé amable.'],
            ['key' => 'pasos', 'title' => 'Garantía', 'body' => "1. Pide el pedido.\n2. Pide una foto del daño.\n3. Pasa el chat a una persona."],
        ]])->assertOk();

    $sections = $this->actingAs($this->owner)->postJson("{$this->api}/agent/instructions/review")->assertOk()->json('sections');
    $kinds = collect($sections)->mapWithKeys(fn ($s) => [$s['key'] => collect($s['issues'])->pluck('kind')->all()])->all();
    expect($kinds['pagos'])->toContain('placeholder')->and($kinds['corta'])->toContain('too_short')->and($kinds['pasos'])->toContain('procedure')
        ->and(($this->in)(fn () => app(ReviewInstructions::class)))->toBeInstanceOf(ReviewInstructions::class);
});

it('solo quien administra la bandeja cambia procedimientos y publica; cada negocio ve los suyos', function () {
    $id = $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures", procedureBody())->assertCreated()->json('procedure.id');

    $agent = $this->userWith2fa();
    $this->ws->users()->attach($agent->id, ['role' => WorkspaceRole::Agent->value]);
    $this->actingAs($agent)->getJson("{$this->api}/agent/procedures")->assertOk()->assertJsonPath('can_manage', false);
    $this->actingAs($agent)->postJson("{$this->api}/agent/procedures", procedureBody(['key' => 'otro']))->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/agent/config/publish")->assertForbidden();

    $other = $this->userWith2fa();
    $otherWs = $this->workspaceFor($other);
    $this->actingAs($other)->putJson("/api/w/{$otherWs->publicId()}/agent/procedures/{$id}", ['name' => 'Mío'])->assertNotFound();
    $this->actingAs($other)->getJson("/api/w/{$otherWs->publicId()}/agent/procedures")->assertJsonPath('procedures', []);
});
