<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Contacts\Support\ContactFieldValues;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Jobs\LearnFromTeam;
use App\Domain\Intelligence\Ai\Agent\Jobs\RememberConversation;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Segments\Models\Segment;
use App\Domain\Services\Leads\Jobs\ExtractLeadBrief;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * El agente ordena el chat (0.24.0, modulos.md M11, inteligencia.md §6.19): cuando atiende solo pone etiquetas de una
 * lista, guarda en la ficha los datos que el cliente escribió (campos propios del negocio, con sus palabras), deja una
 * nota interna y cierra el chat cuando cumplió su objetivo. Nunca pisa lo que llenó una persona, no cierra si la
 * respuesta no salió y en una sugerencia o un seguimiento no ordena nada. De punta a punta con el webhook de Meta.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
    Queue::fake([ExtractLeadBrief::class, QualifyLeadWithAi::class, RescoreLeadHistory::class, RememberConversation::class, LearnFromTeam::class]);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    FakePushNotifier::install();
    $this->graph = [];
    Http::fake(['graph.test/*' => function (HttpRequest $request) {
        $this->graph[] = json_decode($request->body(), true);

        return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]]);
    }]);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 8,
        'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false],
        'organize' => [
            'labels' => ['enabled' => true, 'list' => [['name' => 'Mayorista', 'when' => 'quiere comprar al por mayor'], ['name' => 'Reclamo', 'when' => 'se queja de un pedido']]],
            'fields' => ['enabled' => true], 'notes' => ['enabled' => true, 'when' => null], 'close' => ['enabled' => true, 'when' => null],
        ]]));
    $this->field = fn (array $data) => $this->actingAs($this->owner)->postJson("{$this->api}/contacts/fields", $data)->assertCreated()->json();
});

function organizeSays($test, string $text, string $from = '573001234567'): void
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => $from, 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
    ]]]]]]);

    $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], $body)->assertOk();
}

/** @return list<string> */
function organizeSent($test): array
{
    $messages = array_filter($test->graph, fn (array $m) => in_array($m['type'] ?? null, ['text', 'interactive'], true));

    return array_values(array_map(fn (array $m) => (string) ($m['text']['body'] ?? $m['interactive']['body']['text'] ?? ''), $messages));
}

function organizeChat($test): Conversation
{
    return ($test->in)(fn () => Conversation::query()->where('contact_id', $test->contact->id)->sole());
}

function organizeContact($test): Contact
{
    return ($test->in)(fn () => Contact::query()->findOrFail($test->contact->id));
}

// ── Campos propios del contacto ──────────────────────────────────────────────

it('los campos propios se crean, cambian y borran desde el panel; la clave sale del nombre y no cambia', function () {
    $talla = ($this->field)(['label' => 'Talla', 'type' => 'enum', 'options' => ['S', 'M', 'L'], 'ai_fill' => true, 'ai_hint' => 'La talla de ropa que usa']);
    expect($talla)->toMatchArray(['key' => 'talla', 'label' => 'Talla', 'type' => 'enum', 'options' => ['S', 'M', 'L'], 'ai_fill' => true, 'sensitive' => false]);
    $barrio = ($this->field)(['label' => 'Barrio de entrega', 'type' => 'text', 'ai_fill' => true]);
    expect($barrio['key'])->toBe('barrio_de_entrega');
    // Un campo delicado nunca lo llena la IA.
    $salud = ($this->field)(['label' => 'Condición médica', 'type' => 'text', 'sensitive' => true, 'ai_fill' => true]);
    expect($salud)->toMatchArray(['key' => 'condicion_medica', 'sensitive' => true, 'ai_fill' => false]);

    // Nombre repetido (sin importar mayúsculas) y una lista de una sola opción, no.
    $this->actingAs($this->owner)->postJson("{$this->api}/contacts/fields", ['label' => 'talla', 'type' => 'text'])->assertUnprocessable()->assertJsonValidationErrors('label');
    $this->actingAs($this->owner)->postJson("{$this->api}/contacts/fields", ['label' => 'Color', 'type' => 'enum', 'options' => ['Rojo']])->assertUnprocessable()->assertJsonValidationErrors('options');

    // Cambiar el nombre no cambia la clave (los segmentos y los flujos la usan).
    $this->actingAs($this->owner)->patchJson("{$this->api}/contacts/fields/{$talla['id']}", ['label' => 'Talla de ropa', 'options' => ['S', 'M', 'L', 'XL']])
        ->assertOk()->assertJsonPath('key', 'talla')->assertJsonPath('label', 'Talla de ropa')->assertJsonPath('options', ['S', 'M', 'L', 'XL']);

    $list = $this->actingAs($this->owner)->getJson("{$this->api}/contacts/fields")->assertOk();
    expect($list->json('can_manage'))->toBeTrue()->and(collect($list->json('data'))->pluck('key')->all())->toContain('talla', 'barrio_de_entrega', 'condicion_medica');

    // Un segmento que la usa no deja borrarla; sin segmentos, se borra y los valores de los contactos quedan.
    ($this->in)(fn () => $this->contact->forceFill(['custom_attributes' => ['talla' => 'M']])->save());
    $segment = ($this->in)(fn () => Segment::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Talla M', 'kind' => 'dynamic',
        'definition' => ['op' => 'and', 'conditions' => [['type' => 'attribute', 'field' => 'custom.talla', 'operator' => 'eq', 'value' => 'M']]]]));
    $this->actingAs($this->owner)->deleteJson("{$this->api}/contacts/fields/{$talla['id']}")->assertUnprocessable()->assertJsonValidationErrors('field');
    ($this->in)(fn () => $segment->delete());
    $this->actingAs($this->owner)->deleteJson("{$this->api}/contacts/fields/{$talla['id']}")->assertOk();
    expect(($this->in)(fn () => ContactField::query()->where('key', 'talla')->exists()))->toBeFalse()
        ->and(organizeContact($this)->custom_attributes)->toBe(['talla' => 'M']);
});

it('un agente de la bandeja ve los campos pero no los cambia', function () {
    ($this->field)(['label' => 'Barrio', 'type' => 'text']);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);

    $this->actingAs($agent)->getJson("{$this->api}/contacts/fields")->assertOk()->assertJsonPath('can_manage', false)->assertJsonCount(1, 'data');
    $this->actingAs($agent)->postJson("{$this->api}/contacts/fields", ['label' => 'Talla', 'type' => 'text'])->assertForbidden();
});

it('el perfil del contacto trae los campos y cuáles llenó la IA', function () {
    ($this->field)(['label' => 'Barrio', 'type' => 'text', 'ai_fill' => true]);
    ($this->in)(fn () => $this->contact->forceFill(['custom_attributes' => ['barrio' => 'Chapinero'], 'ai_attributes' => ['barrio' => ['v' => 'Chapinero', 'at' => '2026-12-07T10:00:00-05:00', 'c' => 'cnv_X']]])->save());

    $profile = $this->actingAs($this->owner)->getJson("{$this->api}/contacts/{$this->contact->publicId()}")->assertOk();
    expect($profile->json('custom_fields.0'))->toMatchArray(['key' => 'barrio', 'label' => 'Barrio', 'type' => 'text'])
        ->and($profile->json('ai_filled.barrio'))->toMatchArray(['conversation' => 'cnv_X']);

    // Una persona lo cambió: ya no es de la IA.
    ($this->in)(fn () => $this->contact->forceFill(['custom_attributes' => ['barrio' => 'Usaquén']])->save());
    $profile = $this->actingAs($this->owner)->getJson("{$this->api}/contacts/{$this->contact->publicId()}")->assertOk();
    expect((array) $profile->json('ai_filled'))->toBe([]);
});

it('al guardar el perfil, los campos propios se guardan con su tipo y los vacíos se quitan', function () {
    ($this->field)(['label' => 'Mascotas', 'type' => 'number']);
    ($this->field)(['label' => 'Talla', 'type' => 'enum', 'options' => ['S', 'M', 'L']]);
    $url = "{$this->api}/contacts/{$this->contact->publicId()}";

    $this->actingAs($this->owner)->patchJson($url, ['custom_attributes' => ['mascotas' => 'tres', 'talla' => 'M']])
        ->assertUnprocessable()->assertJsonValidationErrors('custom_attributes.mascotas');
    $this->actingAs($this->owner)->patchJson($url, ['custom_attributes' => ['mascotas' => '3', 'talla' => 'm', 'color_favorito' => 'Azul']])->assertOk();
    expect(organizeContact($this)->custom_attributes)->toBe(['mascotas' => 3, 'talla' => 'M', 'color_favorito' => 'Azul']);
    $this->actingAs($this->owner)->patchJson($url, ['custom_attributes' => ['mascotas' => 3, 'talla' => '', 'color_favorito' => 'Azul']])->assertOk();
    expect(organizeContact($this)->custom_attributes)->toBe(['mascotas' => 3, 'color_favorito' => 'Azul']);
});

it('los valores que guarda la IA salen de las palabras del cliente y respetan el tipo', function () {
    $field = fn (string $type, ?array $options = null) => new ContactField(['key' => 'x', 'label' => 'X', 'type' => $type, 'options' => $options]);
    $said = ['Hola, vivo en Chapinero y tengo 3 perros', 'mi talla es M'];

    expect(ContactFieldValues::fromCustomer($field('text'), 'Chapinero', 'vivo en Chapinero', $said))->toBe(['ok' => true, 'value' => 'Chapinero'])
        ->and(ContactFieldValues::fromCustomer($field('text'), 'Usaquén', 'vivo en Usaquén', $said)['ok'])->toBeFalse()
        ->and(ContactFieldValues::fromCustomer($field('number'), '3', 'tengo 3 perros', $said))->toBe(['ok' => true, 'value' => 3])
        ->and(ContactFieldValues::fromCustomer($field('number'), '4', 'tengo 3 perros', $said)['ok'])->toBeFalse()
        ->and(ContactFieldValues::fromCustomer($field('enum', ['S', 'M', 'L']), 'm', 'mi talla es M', $said))->toBe(['ok' => true, 'value' => 'M'])
        ->and(ContactFieldValues::fromCustomer($field('enum', ['S', 'M', 'L']), 'XL', 'mi talla es M', $said)['ok'])->toBeFalse()
        ->and(ContactFieldValues::fromCustomer($field('bool'), 'sí', 'tengo 3 perros', $said))->toBe(['ok' => true, 'value' => true])
        ->and(ContactFieldValues::fromCustomer($field('date'), '2027-03-15', 'tengo 3 perros', $said))->toBe(['ok' => true, 'value' => '2027-03-15'])
        ->and(ContactFieldValues::fromCustomer($field('date'), '15 de marzo', 'tengo 3 perros', $said)['ok'])->toBeFalse()
        // Nunca correos ni teléfonos.
        ->and(ContactFieldValues::fromCustomer($field('text'), '3001234567', 'tengo 3 perros', [...$said, 'mi número 3001234567'])['ok'])->toBeFalse();

    // Lo que escribe una persona en el panel.
    expect(ContactFieldValues::normalize($field('number'), '12,5'))->toBe(['ok' => true, 'value' => 12.5])
        ->and(ContactFieldValues::normalize($field('enum', ['S', 'M']), 'x')['ok'])->toBeFalse()
        ->and(ContactFieldValues::normalize($field('text'), '  '))->toBe(['ok' => true, 'value' => null]);
});

// ── El agente ordena el chat ─────────────────────────────────────────────────

it('atendiendo solo pone la etiqueta, guarda el dato del cliente y deja la nota sin decírselo', function () {
    ($this->field)(['label' => 'Barrio', 'type' => 'text', 'ai_fill' => true, 'ai_hint' => 'Barrio donde recibe los pedidos']);
    ($this->field)(['label' => 'Notas privadas', 'type' => 'text']);
    $ai = FakeAiGateway::install()
        ->callTool('add_label', ['label' => 'Mayorista'])
        ->callTool('save_contact_field', ['field' => 'barrio', 'value' => 'Chapinero', 'quote' => 'vivo en Chapinero'])
        ->callTool('add_note', ['text' => 'Quiere 20 cajas para su tienda; pregunta por precio al por mayor. Su correo es ana@ejemplo.com'])
        ->reply('¡Claro! Te ayudo con las 20 cajas. ¿De qué referencia las necesitas?');
    organizeSays($this, 'Hola, vivo en Chapinero y quiero comprar 20 cajas para mi tienda');

    expect(organizeSent($this))->toBe(['¡Claro! Te ayudo con las 20 cajas. ¿De qué referencia las necesitas?']);
    // Las herramientas y su regla en el system; solo los campos que puede llenar.
    expect($ai->requests[0]['tools'])->toContain('add_label', 'save_contact_field', 'add_note', 'close_conversation')
        ->and($ai->requests[0]['request']->system)->toContain('Ordenar el chat')->toContain('nunca le cuentes a la persona');
    $c = organizeChat($this);
    expect($c->labels)->toBe(['Mayorista'])->and($c->status)->toBe('open');
    $contact = organizeContact($this);
    expect($contact->custom_attributes)->toBe(['barrio' => 'Chapinero'])
        ->and(ContactFieldValues::aiFilled($contact))->toHaveKey('barrio')
        ->and(ContactFieldValues::aiFilled($contact)['barrio']['conversation'])->toBe($c->publicId());
    $note = ($this->in)(fn () => ConversationNote::query()->sole());
    expect($note->user_id)->toBeNull()->and($note->body)->toContain('Quiere 20 cajas')->not->toContain('ana@ejemplo.com');

    // La historia del chat lo dice con actor IA; el turno guarda qué hizo, sin el valor ni el texto de la nota.
    $events = ($this->in)(fn () => ConversationEvent::query()->whereIn('kind', ['label', 'contact_field', 'note'])->orderBy('id')->get());
    expect($events->map(fn ($e) => $e->kind.':'.$e->actor)->all())->toBe(['label:ai', 'contact_field:ai', 'note:ai'])
        ->and($events[1]->data)->toBe(['keys' => ['barrio'], 'labels' => ['Barrio']]);
    $turn = ($this->in)(fn () => AgentTurn::query()->sole());
    expect($turn->validation['organize'])->toBe([['kind' => 'label', 'labels' => ['Mayorista']], ['kind' => 'field', 'key' => 'barrio', 'result' => 'saved'], ['kind' => 'note']]);

    $chat = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$c->publicId()}")->assertOk();
    $lines = collect($chat->json('events'))->filter(fn ($e) => in_array($e['kind'], ['label', 'contact_field'], true))->values();
    expect($lines->map(fn ($e) => [$e['kind'], $e['actor']['kind'], $e['data']])->all())
        ->toBe([['label', 'ai', ['labels' => 'Mayorista']], ['contact_field', 'ai', ['fields' => 'Barrio']]])
        ->and(collect($chat->json('notes'))->first()['by_ai'])->toBeTrue();
});

it('no guarda lo que el cliente no dijo ni pisa lo que llenó una persona; sí cambia lo que guardó ella misma', function () {
    ($this->field)(['label' => 'Barrio', 'type' => 'text', 'ai_fill' => true]);
    ($this->field)(['label' => 'Talla', 'type' => 'enum', 'options' => ['S', 'M', 'L'], 'ai_fill' => true]);
    ($this->in)(fn () => $this->contact->forceFill(['custom_attributes' => ['talla' => 'S']])->save());
    $ai = FakeAiGateway::install()
        ->callTool('save_contact_field', ['field' => 'barrio', 'value' => 'Usaquén', 'quote' => 'vivo en Usaquén'])
        ->callTool('save_contact_field', ['field' => 'talla', 'value' => 'M', 'quote' => 'soy talla M'])
        ->reply('¡Perfecto! Te ayudo con eso.');
    organizeSays($this, 'Hola, soy talla M y vivo en Chapinero');

    $contact = organizeContact($this);
    expect($contact->custom_attributes)->toBe(['talla' => 'S'])->and($contact->ai_attributes)->toBeNull();
    expect(($this->in)(fn () => ConversationEvent::query()->where('kind', 'contact_field')->exists()))->toBeFalse();

    // Lo que guardó la IA antes sí lo puede cambiar cuando el cliente da otro dato.
    ($this->in)(fn () => $this->contact->forceFill(['custom_attributes' => ['talla' => 'S', 'barrio' => 'Chapinero'], 'ai_attributes' => ['barrio' => ['v' => 'Chapinero', 'at' => null, 'c' => null]]])->save());
    FakeAiGateway::install()
        ->callTool('save_contact_field', ['field' => 'barrio', 'value' => 'Teusaquillo', 'quote' => 'me mudé a Teusaquillo'])
        ->reply('¡Listo, anotado!');
    organizeSays($this, 'Ah, ya me mudé a Teusaquillo');
    expect(organizeContact($this)->custom_attributes)->toBe(['talla' => 'S', 'barrio' => 'Teusaquillo']);
});

it('cierra el chat después de la despedida y se abre solo si el cliente vuelve a escribir', function () {
    FakeAiGateway::install()
        ->callTool('close_conversation', ['reason' => 'Ya recibió la información del envío y se despidió.'])
        ->reply('¡Con gusto, Ana! Que tengas un lindo día.');
    organizeSays($this, 'Listo, muchas gracias, eso era todo');

    expect(organizeSent($this))->toBe(['¡Con gusto, Ana! Que tengas un lindo día.']);
    $c = organizeChat($this);
    expect($c->status)->toBe('closed');
    $event = ($this->in)(fn () => ConversationEvent::query()->where('kind', 'status')->sole());
    expect($event->actor)->toBe('ai')->and($event->data)->toMatchArray(['from' => 'open', 'to' => 'closed', 'reason' => 'Ya recibió la información del envío y se despidió.']);
    $chat = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$c->publicId()}")->assertOk();
    expect(collect($chat->json('events'))->firstWhere('kind', 'status'))->toMatchArray(['actor' => ['kind' => 'ai', 'name' => null], 'data' => ['reason' => 'Ya recibió la información del envío y se despidió.', 'to' => 'closed', 'from' => 'open']]);

    FakeAiGateway::install()->reply('¡Hola de nuevo! ¿En qué te ayudo?');
    organizeSays($this, 'Hola otra vez, una pregunta más');
    expect(organizeChat($this)->status)->toBe('open')->and(organizeSent($this))->toHaveCount(2);
});

it('no cierra si pasa el chat a una persona: la etiqueta y la nota sí quedan', function () {
    FakeAiGateway::install()
        ->callTool('add_label', ['label' => 'Reclamo'])
        ->callTool('close_conversation', ['reason' => 'Ya respondí.'])
        ->callTool('handoff_to_human', ['reason' => 'upset', 'summary' => 'El pedido llegó roto y está molesta.'])
        ->reply('Lo siento mucho. Una persona del equipo sigue contigo ahora mismo.');
    organizeSays($this, 'El pedido llegó roto, estoy muy molesta');

    $c = organizeChat($this);
    expect($c->status)->toBe('open')->and($c->labels)->toBe(['Reclamo']);
    $turn = ($this->in)(fn () => AgentTurn::query()->sole());
    expect($turn->status)->toBe('handoff')
        ->and(collect($turn->validation['organize'])->firstWhere('kind', 'close'))->toBe(['kind' => 'close', 'reason' => 'Ya respondí.', 'skipped' => 'not_replied']);
});

it('una etiqueta que no está en la lista no se pone y nada se ordena en una sugerencia', function () {
    FakeAiGateway::install()->callTool('add_label', ['label' => 'Inventada'])->reply('¡Hola! ¿En qué te ayudo?');
    organizeSays($this, 'Hola');
    expect(organizeChat($this)->labels ?? [])->toBe([]);

    // En sugerencia (una persona revisa antes de enviar) el agente no tiene las herramientas.
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['default_mode' => 'assist']));
    ($this->in)(fn () => organizeChat($this)->forceFill(['ai_mode' => 'assist'])->save());
    $ai = FakeAiGateway::install()->reply('Claro, te cuento.');
    organizeSays($this, '¿Tienen envíos a Bogotá?');
    expect($ai->requests)->not->toBeEmpty()
        ->and(collect($ai->requests)->pluck('tools')->flatten()->all())->not->toContain('add_label')->not->toContain('close_conversation');
});

it('apagado no ofrece herramientas ni regla', function () {
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['organize' => null]));
    $ai = FakeAiGateway::install()->reply('¡Hola!');
    organizeSays($this, 'Hola');

    expect($ai->requests[0]['tools'])->not->toContain('add_label')->not->toContain('save_contact_field')->not->toContain('add_note')->not->toContain('close_conversation')
        ->and($ai->requests[0]['request']->system)->not->toContain('Ordenar el chat');
});

// ── «Pruébalo» y ajustes ─────────────────────────────────────────────────────

it('en «Pruébalo» dice lo que habría ordenado sin tocar nada', function () {
    ($this->field)(['label' => 'Barrio', 'type' => 'text', 'ai_fill' => true]);
    FakeAiGateway::install()
        ->callTool('add_label', ['label' => 'Mayorista'])
        ->callTool('save_contact_field', ['field' => 'barrio', 'value' => 'Chapinero', 'quote' => 'vivo en Chapinero'])
        ->callTool('close_conversation', ['reason' => 'Se despidió.'])
        ->reply('¡Gracias a ti!');
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => 'Vivo en Chapinero, quiero 20 cajas. Gracias, eso era todo']]])->assertOk();

    expect($res->json('reply'))->toBe('¡Gracias a ti!')
        ->and($res->json('organize'))->toBe([
            ['kind' => 'label', 'label' => 'Mayorista'],
            ['kind' => 'field', 'key' => 'barrio', 'label' => 'Barrio', 'value' => 'Chapinero'],
            ['kind' => 'close', 'reason' => 'Se despidió.'],
        ]);
    expect(($this->in)(fn () => ConversationEvent::query()->count()))->toBe(0)
        ->and(organizeContact($this)->custom_attributes)->toBeNull();
});

it('se configura en borrador, se publica y no deja prender las etiquetas sin ninguna', function () {
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['organize' => null]));
    $base = ['enabled' => true, 'default_mode' => 'auto', 'max_steps' => 8];

    $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", $base + ['draft' => true, 'organize' => ['labels' => ['enabled' => true, 'list' => []]]])
        ->assertUnprocessable()->assertJsonValidationErrors('organize.labels.list');

    $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", $base + ['draft' => true, 'organize' => [
        'labels' => ['enabled' => true, 'list' => [['name' => 'Mayorista', 'when' => 'compra al por mayor'], ['name' => 'mayorista', 'when' => 'repetida']]],
        'close' => ['enabled' => true, 'when' => 'ya pagó y recibió el enlace de seguimiento'],
    ]])->assertOk()->assertJsonPath('settings.organize.labels.list', [['name' => 'Mayorista', 'when' => 'compra al por mayor']])
        ->assertJsonPath('settings.organize.close', ['enabled' => true, 'when' => 'ya pagó y recibió el enlace de seguimiento'])
        ->assertJsonPath('settings.organize.notes.enabled', false);

    // Lo publicado sigue apagado hasta publicar.
    expect(($this->in)(fn () => AgentSettings::current($this->ws->id))->organizeRules()['close']['enabled'])->toBeFalse();
    $changes = $this->actingAs($this->owner)->getJson("{$this->api}/agent/config")->assertOk()->json('changes');
    expect(collect($changes)->map(fn ($c) => $c['kind'].':'.$c['key'])->all())->toContain('setting:organize');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/publish")->assertOk();
    $rules = ($this->in)(fn () => AgentSettings::current($this->ws->id))->organizeRules();
    expect($rules['close'])->toBe(['enabled' => true, 'when' => 'ya pagó y recibió el enlace de seguimiento'])
        ->and($rules['labels']['list'])->toBe([['name' => 'Mayorista', 'when' => 'compra al por mayor']]);
});
