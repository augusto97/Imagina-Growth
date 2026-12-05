<?php

use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Actions\UpdateContactMemory;
use App\Domain\Intelligence\Ai\Agent\Jobs\RememberConversation;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\ContactMemory;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * Lote 0.12.0 (inteligencia.md §6.9): el agente recuerda lo que cada persona le dijo. Después de conversar, una IA
 * económica anota los datos que dio la persona, cada uno con la frase suya que lo respalda (lo que no se puede comprobar
 * no queda), y lo que quedó pendiente. Va en el contexto de cada turno, también en otra conversación días después; el
 * equipo lo ve en el chat y lo puede olvidar; se borra, se exporta y se une con el contacto.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00:00', 'UTC'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001', 'config' => ['phone_number_id' => '1001', 'access_token' => 'EAAG-prueba']]));
    $this->contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Laura', 'phone' => '+573001112233']));
    $this->conversation = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id,
        'channel_account_id' => $this->account->id, 'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]));
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'profile' => ['about' => 'Hacemos páginas web.'], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    $this->dispatcher = FakeMessageDispatcher::install();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    Http::fake(['graph.facebook.com/*' => Http::response(['success' => true])]);
});

function memoryMessage($test, string $text, bool $out = false, ?CarbonInterface $at = null, ?Conversation $conversation = null): Message
{
    $conversation ??= $test->conversation;

    return ($test->in)(function () use ($test, $text, $out, $at, $conversation) {
        $m = new Message;
        $m->forceFill([
            'workspace_id' => $test->ws->id, 'contact_id' => $conversation->contact_id, 'channel_account_id' => $conversation->channel_account_id, 'conversation_id' => $conversation->id,
            'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.uniqid(), 'direction' => $out ? 'out' : 'in', 'kind' => 'service',
            'source_type' => 'inbox', 'status' => $out ? 'sent' : 'received', 'payload' => ['type' => 'text', 'text' => $text],
            'idempotency_key' => $out ? 'agent:'.uniqid() : null, 'created_at' => $at ?? now(),
        ])->save();

        return $m;
    });
}

/** La conversación de la captura: la IA preguntó y la persona respondió en tres mensajes seguidos. */
function memoryChat($test): void
{
    memoryMessage($test, 'Hola, quiero una página web', at: now()->subMinutes(5));
    memoryMessage($test, '¡Hola! ¿Qué tipo de página necesitas? ¿Ya tienen página o empezarían desde cero?', out: true, at: now()->subMinutes(4));
    memoryMessage($test, 'Informativo', at: now()->subMinutes(3));
    memoryMessage($test, 'Recibir pedidos por wsp', at: now()->subMinutes(3));
    memoryMessage($test, 'Desde cero', at: now()->subMinutes(3));
}

function memoryAnswer(): array
{
    return [
        'datos' => [
            ['dato' => 'Quiere una página informativa', 'frase' => 'Informativo'],
            ['dato' => 'Quiere recibir pedidos por WhatsApp', 'frase' => 'Recibir pedidos por wsp'],
            ['dato' => 'Empieza desde cero, todavía no tiene página', 'frase' => 'Desde cero'],
            // No se puede comprobar: la frase no está en lo que escribió la persona.
            ['dato' => 'Vive en Medellín', 'frase' => 'soy de Medellín'],
            // La cifra no la dijo la persona.
            ['dato' => 'Tiene un presupuesto de 2 millones para la página', 'frase' => 'quiero una página web'],
            // Datos de contacto: nunca.
            ['dato' => 'Su correo es laura@correo.co', 'frase' => 'Informativo'],
        ],
        'pendiente' => 'Enviarle los planes de página informativa',
    ];
}

it('anota lo que la persona dijo, solo lo que respalda una frase suya, y lo guarda cifrado', function () {
    memoryChat($this);
    $ai = FakeAiGateway::install()->replyJson(memoryAnswer());

    $memory = ($this->in)(fn () => app(UpdateContactMemory::class)->fromConversation($this->conversation));

    expect($memory->texts())->toBe(['Quiere una página informativa', 'Quiere recibir pedidos por WhatsApp', 'Empieza desde cero, todavía no tiene página'])
        ->and($memory->pending)->toBe('Enviarle los planes de página informativa')
        ->and($ai->requests[0]['request']->feature)->toBe('agent_memory')
        // A la IA no le llegan el teléfono ni el nombre completo de la persona.
        ->and((string) json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->not->toContain('3001112233')
        ->and((string) DB::table('ai_contact_memories')->value('facts'))->not->toContain('informativa');

    // Sin mensajes nuevos de la persona, no vuelve a gastar una llamada.
    ($this->in)(fn () => app(UpdateContactMemory::class)->fromConversation($this->conversation));
    expect($ai->requests)->toHaveCount(1);
});

it('lo que recuerda va en el contexto del turno, también en otra conversación, y nunca en las instrucciones', function () {
    ($this->in)(fn () => ContactMemory::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id,
        'facts' => [['text' => 'Empieza desde cero, todavía no tiene página', 'quote' => 'Desde cero']], 'pending' => 'Enviarle los planes de página informativa']));
    // Otra conversación (otro número del negocio) con la misma persona.
    $second = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WA 2', 'status' => 'active', 'external_id' => '1002', 'config' => ['phone_number_id' => '1002', 'access_token' => 'EAAG-prueba']]));
    $other = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id,
        'channel_account_id' => $second->id, 'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]));
    $inbound = memoryMessage($this, 'Hola de nuevo, ¿me pasas los planes?', conversation: $other);
    $ai = FakeAiGateway::install()->reply('¡Claro! Te paso los planes de página informativa.');

    ($this->in)(fn () => app(ConversationAgent::class)->onInbound($other->fresh(), $inbound));

    $request = $ai->requests[0]['request'];
    $last = $request->messages[count($request->messages) - 1];
    expect($last['content'][0]['text'])->toContain('Lo que ya sabes de esta persona')->toContain('Empieza desde cero, todavía no tiene página')
        ->toContain('Quedó pendiente de antes: Enviarle los planes de página informativa')
        ->and($request->system)->not->toContain('Empieza desde cero');
});

it('se actualiza cuando la conversación se calma, no mientras la persona sigue escribiendo', function () {
    memoryChat($this);
    memoryMessage($this, '¿Y cuánto se demoran?');
    $ai = FakeAiGateway::install()->replyJson(memoryAnswer());

    ($this->in)(fn () => RememberConversation::dispatch($this->ws->id, $this->conversation->id));
    expect($ai->requests)->toBe([]);

    $this->travel(60)->seconds();
    ($this->in)(fn () => RememberConversation::dispatch($this->ws->id, $this->conversation->id));
    expect($ai->requests)->toHaveCount(1)
        ->and(($this->in)(fn () => ContactMemory::query()->where('contact_id', $this->contact->id)->firstOrFail()->texts()))->toHaveCount(3);
});

it('con la memoria apagada no recuerda ni usa lo que sabía', function () {
    memoryChat($this);
    ($this->in)(fn () => AgentSettings::query()->update(['learning' => json_encode(['mode' => 'auto', 'memory' => false])]));
    ($this->in)(fn () => ContactMemory::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id,
        'facts' => [['text' => 'Empieza desde cero', 'quote' => 'Desde cero']]]));
    $ai = FakeAiGateway::install()->reply('¡Hola! ¿En qué te ayudo?');

    expect(($this->in)(fn () => app(UpdateContactMemory::class)->fromConversation($this->conversation)))->toBeNull()
        ->and($ai->requests)->toBe([]);

    $inbound = memoryMessage($this, 'Hola');
    ($this->in)(fn () => app(ConversationAgent::class)->onInbound($this->conversation->fresh(), $inbound));
    expect((string) json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->not->toContain('Lo que ya sabes de esta persona');
});

it('el chat muestra lo que recuerda la IA y se puede olvidar un dato o todo', function () {
    ($this->in)(fn () => ContactMemory::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id,
        'facts' => [['text' => 'Quiere una página informativa', 'quote' => 'Informativo'], ['text' => 'Empieza desde cero', 'quote' => 'Desde cero']],
        'pending' => 'Enviarle los planes']));
    $url = "{$this->api}/inbox/conversations/{$this->conversation->publicId()}";

    $this->actingAs($this->owner)->getJson("{$url}/panel")->assertOk()
        ->assertJsonPath('ai_memory.facts', ['Quiere una página informativa', 'Empieza desde cero'])->assertJsonPath('ai_memory.pending', 'Enviarle los planes');

    $this->actingAs($this->owner)->deleteJson("{$url}/ai-memory", ['index' => 0])->assertOk()->assertJsonPath('ai_memory.facts', ['Empieza desde cero']);
    $this->actingAs($this->owner)->deleteJson("{$url}/ai-memory", ['index' => 5])->assertNotFound();
    $this->actingAs($this->owner)->deleteJson("{$url}/ai-memory")->assertOk()->assertJsonPath('ai_memory', null);
    expect(($this->in)(fn () => ContactMemory::query()->count()))->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'contact.ai_memory_forgotten')->count())->toBe(2);

    // Quien no ve el chat no ve ni borra lo que recuerda la IA.
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    ($this->in)(fn () => $this->conversation->forceFill(['assignee_id' => $this->owner->id])->save());
    $this->actingAs($agent)->deleteJson("{$url}/ai-memory")->assertNotFound();
});

it('se exporta y se borra con los datos de la persona; la lección aprendida en su chat se queda sin el ejemplo', function () {
    ($this->in)(fn () => ContactMemory::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id,
        'facts' => [['text' => 'Quiere una página informativa', 'quote' => 'Informativo']]]));
    $lesson = ($this->in)(fn () => AgentLesson::query()->create(['workspace_id' => $this->ws->id, 'lesson' => 'Si preguntan por tiendas, ofrece el plan de tienda.',
        'kind' => 'behavior', 'status' => 'active', 'source' => 'team_reply', 'conversation_id' => $this->conversation->id,
        'example' => ['customer' => 'Quiero vender por internet', 'team' => 'Te recomiendo el plan de tienda'], 'lesson_hash' => sha1('x')]));

    $export = ($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $this->contact));
    expect($export['ai_memory'][0]['facts'])->toBe(['Quiere una página informativa']);

    $counts = ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact->fresh()));
    $lesson = ($this->in)(fn () => $lesson->fresh());
    expect($counts['ai_memories'])->toBe(1)->and(DB::table('ai_contact_memories')->count())->toBe(0)
        ->and($lesson->status)->toBe('active')->and($lesson->example)->toBeNull()->and($lesson->conversation_id)->toBeNull();
});

it('al fusionar dos contactos, lo que recordaba de los dos queda en el ganador y se sigue usando en el chat del perdedor', function () {
    $loser = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Lau', 'email' => 'lau@correo.co']));
    ($this->in)(function () use ($loser) {
        ContactMemory::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id,
            'facts' => [['text' => 'Quiere una página informativa', 'quote' => 'Informativo']]]);
        $this->travel(1)->minutes();
        ContactMemory::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $loser->id,
            'facts' => [['text' => 'Empieza desde cero', 'quote' => 'Desde cero'], ['text' => 'Quiere una página informativa', 'quote' => 'Informativo']], 'pending' => 'Enviarle los planes']);
    });

    ($this->in)(fn () => app(MergeContacts::class)->handle($this->contact->fresh(), $loser->fresh(), 'manual'));

    $memories = ($this->in)(fn () => ContactMemory::query()->get());
    expect($memories)->toHaveCount(1)->and($memories[0]->contact_id)->toBe($this->contact->id)
        ->and($memories[0]->texts())->toBe(['Empieza desde cero', 'Quiere una página informativa'])->and($memories[0]->pending)->toBe('Enviarle los planes');

    // Una conversación que seguía con el perdedor lee la memoria del ganador.
    $chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $loser->id,
        'channel_account_id' => $this->account->id, 'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]));
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$chat->publicId()}/panel")->assertOk()
        ->assertJsonPath('ai_memory.facts', ['Empieza desde cero', 'Quiere una página informativa']);
});

it('la purga nocturna borra las memorias que nadie toca hace dos años y el ejemplo de las lecciones viejas', function () {
    ($this->in)(function () {
        ContactMemory::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'facts' => [['text' => 'Quiere una página', 'quote' => 'página']]]);
        AgentLesson::query()->create(['workspace_id' => $this->ws->id, 'lesson' => 'Ofrece el plan de tienda.', 'kind' => 'behavior', 'status' => 'active',
            'source' => 'team_reply', 'example' => ['customer' => 'Quiero vender'], 'lesson_hash' => sha1('y')]);
    });
    $this->travel(200)->days();
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(DB::table('ai_agent_lessons')->whereNull('example')->count())->toBe(1)->and(DB::table('ai_contact_memories')->count())->toBe(1);

    $this->travel(600)->days();
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(DB::table('ai_contact_memories')->count())->toBe(0)->and(DB::table('ai_agent_lessons')->count())->toBe(1);
});
