<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\OneByOne\OneByOneList;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\FlowFixtures;
use Tests\Feature\Flows\Support\PolicyDispatcherStub;

/*
 * «Escribirles uno por uno» desde un grupo (0.27.0, K4): la lista por páginas con lo último que escribió cada persona y
 * si se le puede escribir, el mensaje sugerido bajo demanda y enviar de a uno por el despachador.
 */
uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    // Jueves 10 de diciembre de 2026, 10:00 en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->wa = ($this->in)(fn () => ChannelAccount::query()->where('channel', 'whatsapp')->firstOrFail());
    $this->segment = ($this->in)(fn () => Segment::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Clientes dormidos', 'kind' => 'static']));
    $this->api = "/api/w/{$this->ws->publicId()}/one-by-one";
});

/** @param list<Contact> $contacts */
function oneByOneMembers($test, array $contacts): void
{
    foreach ($contacts as $c) {
        DB::table('segment_memberships')->insert(['segment_id' => $test->segment->id, 'contact_id' => $c->id, 'workspace_id' => $test->ws->id, 'entered_at' => now()]);
    }
}

function oneByOneChat($test, Contact $contact, string $text, CarbonImmutable $at): Conversation
{
    return ($test->in)(function () use ($test, $contact, $text, $at) {
        $c = Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id, 'status' => 'open',
            'window_expires_at' => $at->addDay(), 'last_inbound_at' => $at, 'last_message_at' => $at, 'opened_at' => $at]);
        Message::query()->forceCreate(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id, 'channel' => 'whatsapp',
            'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.Str::random(8), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
            'payload' => ['text' => $text], 'conversation_id' => $c->id, 'created_at' => $at]);

        return $c;
    });
}

it('lista a cada persona con lo último que escribió, por dónde saldría y si se le puede escribir, por páginas', function () {
    $luis = $this->flowContact('luis@empresa.co', '+573005550001');
    $noConsent = $this->flowContact('nadie@empresa.co', '+573005550009', []);
    $mail = $this->flowContact('solo@correo.co', null);
    oneByOneMembers($this, [$this->contact, $luis, $noConsent, $mail]);
    oneByOneChat($this, $this->contact, '¿Todavía tienen la chaqueta azul en talla M?', CarbonImmutable::now()->subHours(3));
    for ($i = 0; $i < 25; $i++) {
        oneByOneMembers($this, [$this->flowContact("p{$i}@relleno.co", null, [])]);
    }

    $res = $this->actingAs($this->owner)->getJson($this->api.'?source='.$this->segment->publicId())->assertOk();
    expect($res->json('total'))->toBe(29)->and($res->json('per_page'))->toBe(OneByOneList::PER_PAGE)->and($res->json('pages'))->toBe(2)
        ->and($res->json('items'))->toHaveCount(25)->and($res->json('source.label'))->toBe('Clientes dormidos');
    $page2 = $this->actingAs($this->owner)->getJson($this->api.'?source='.$this->segment->publicId().'&page=2')->assertOk();
    $items = collect([...$res->json('items'), ...$page2->json('items')])->keyBy('contact.id');
    expect($items)->toHaveCount(29);

    $ana = $items[$this->contact->publicId()];
    expect($ana['reach'])->toBe(['mode' => 'text', 'channel' => 'whatsapp', 'reason' => null])
        ->and($ana['policy']['status'])->toBe('allow')
        ->and($ana['last_message']['text'])->toBe('¿Todavía tienen la chaqueta azul en talla M?')
        ->and($ana['sent'])->toBeNull();
    // Sin chat abierto: la plantilla de marketing aprobada; sin consentimiento, no se puede.
    expect($items[$luis->publicId()]['reach']['mode'])->toBe('template')->and($items[$luis->publicId()]['policy']['status'])->toBe('allow');
    expect($items[$noConsent->publicId()]['policy'])->toMatchArray(['status' => 'deny', 'reason' => 'no_consent']);
    expect($items[$mail->publicId()]['reach']['mode'])->toBe('email');
    // Sin el texto de nadie en la respuesta más allá de lo último que escribió.
    expect(json_encode($res->json()))->not->toContain('+573005550001')->not->toContain('luis@empresa.co');
});

it('sugiere el mensaje de reactivación con la IA solo de la persona que se abre, con las cifras validadas', function () {
    $ai = FakeAiGateway::install();
    $ai->replyJson(['mensaje' => 'Hola Ana, ¿pudiste ver la chaqueta azul? Te la separo si quieres.', 'resumen' => 'Preguntó por la chaqueta azul.']);
    oneByOneMembers($this, [$this->contact]);
    oneByOneChat($this, $this->contact, '¿Todavía tienen la chaqueta azul en talla M?', CarbonImmutable::now()->subHours(3));

    $body = ['source' => $this->segment->publicId(), 'contact' => $this->contact->publicId()];
    $res = $this->actingAs($this->owner)->postJson($this->api.'/suggest', $body)->assertOk();
    expect($res->json('source'))->toBe('ai')->and($res->json('text'))->toContain('chaqueta azul')
        ->and($res->json('reach.mode'))->toBe('text')->and(end($ai->requests)['request']->feature)->toBe('reactivation');
    // La segunda vez sale de la caché: no vuelve a llamar a la IA.
    $calls = count($ai->requests);
    $this->actingAs($this->owner)->postJson($this->api.'/suggest', $body)->assertOk()->assertJsonPath('source', 'ai');
    expect($ai->requests)->toHaveCount($calls);

    // Quien no está en el grupo no tiene mensaje sugerido (ni se sabe si existe).
    $other = $this->flowContact('otro@empresa.co', '+573005550004');
    $this->actingAs($this->owner)->postJson($this->api.'/suggest', ['source' => $this->segment->publicId(), 'contact' => $other->publicId()])->assertNotFound();
});

it('sin respuesta de la IA, el texto de plantilla; el rol agente no abre la lista de un grupo', function () {
    $ai = FakeAiGateway::install();
    oneByOneMembers($this, [$this->contact]);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    // El agente no ve todos los contactos: no abre la lista de un grupo.
    $this->actingAs($agent)->getJson($this->api.'?source='.$this->segment->publicId())->assertForbidden();

    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $res = $this->actingAs($marketing)->postJson($this->api.'/suggest', ['source' => $this->segment->publicId(), 'contact' => $this->contact->publicId()])->assertOk();
    expect($res->json('reach.mode'))->toBe('template');
    // Marketing sí usa la IA; sin respuesta guionada, el texto sin IA.
    expect($res->json('source'))->toBe('fallback')->and($res->json('text'))->toContain('Hola Ana');
    expect($ai->requests)->not->toBeEmpty();
});

it('envía de a uno: texto en su chat con la ventana abierta, plantilla de marketing en un chat nuevo fuera de ella, sin repetir', function () {
    $fake = FakeMessageDispatcher::install();
    $luis = $this->flowContact('luis@empresa.co', '+573005550001');
    oneByOneMembers($this, [$this->contact, $luis]);
    $chat = oneByOneChat($this, $this->contact, '¿Todavía tienen la chaqueta azul?', CarbonImmutable::now()->subHours(3));

    $body = ['source' => $this->segment->publicId(), 'contact' => $this->contact->publicId(), 'text' => 'Sí, Ana: te la separo hoy.', 'client_id' => (string) Str::uuid()];
    $this->actingAs($this->owner)->postJson($this->api.'/send', $body)->assertCreated()->assertJsonPath('mode', 'text');
    $this->actingAs($this->owner)->postJson($this->api.'/send', $body)->assertOk(); // el doble clic no reenvía
    expect($fake->dispatched)->toHaveCount(1)->and($fake->dispatched[0]->kind->value)->toBe('service')
        ->and($fake->dispatched[0]->sourceType)->toBe('inbox')->and($fake->dispatched[0]->sourceId)->toBe($chat->id)
        ->and($fake->dispatched[0]->context['text'])->toBe($body['text']);
    // Con otra `client_id`, a la misma persona desde la misma lista: no se le vuelve a escribir hoy.
    $this->actingAs($this->owner)->postJson($this->api.'/send', ['client_id' => (string) Str::uuid()] + $body)
        ->assertStatus(409)->assertJsonPath('reason', 'already_sent');
    expect($fake->dispatched)->toHaveCount(1);
    $listed = collect($this->actingAs($this->owner)->getJson($this->api.'?source='.$this->segment->publicId())->json('items'))->keyBy('contact.id');
    expect($listed[$this->contact->publicId()]['sent']['channel'])->toBe('whatsapp');

    // Luis no tiene chat: se abre uno en el WhatsApp por defecto y sale la plantilla de marketing con el texto (en una
    // línea: una variable de plantilla de WhatsApp no admite saltos).
    $this->actingAs($this->owner)->postJson($this->api.'/send', ['source' => $this->segment->publicId(), 'contact' => $luis->publicId(),
        'text' => "Hola Luis,\n\nllegó la colección nueva. ¿Te muestro?", 'client_id' => (string) Str::uuid()])->assertCreated()->assertJsonPath('mode', 'template');
    $sent = end($fake->dispatched);
    $newChat = ($this->in)(fn () => Conversation::query()->where('contact_id', $luis->id)->firstOrFail());
    expect($sent->kind->value)->toBe('marketing')->and($sent->templateId)->not->toBeNull()->and($sent->sourceId)->toBe($newChat->id)
        ->and($sent->context['bandeja']['mensaje'])->toBe('Hola Luis, llegó la colección nueva. ¿Te muestro?')
        ->and($sent->context['reactivacion']['mensaje'])->toBe('Hola Luis, llegó la colección nueva. ¿Te muestro?');

    // Auditoría sin el texto ni los datos de la persona.
    $audits = DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'segment.one_by_one_sent')->get();
    expect($audits)->toHaveCount(2)->and((string) $audits[0]->changes)->not->toContain('Ana')->not->toContain('chaqueta');
});

it('nada sale sin consentimiento ni fuera del horario legal', function () {
    PolicyDispatcherStub::install();
    $noConsent = $this->flowContact('nadie@empresa.co', '+573005550009', []);
    oneByOneMembers($this, [$noConsent, $this->contact]);
    $this->actingAs($this->owner)->postJson($this->api.'/send', ['source' => $this->segment->publicId(), 'contact' => $noConsent->publicId(), 'text' => 'Hola', 'client_id' => (string) Str::uuid()])
        ->assertStatus(422)->assertJsonPath('reason', 'no_consent');

    // Domingo: el marketing se aplaza al lunes, y la lista lo dice antes de enviar.
    $this->travelTo(CarbonImmutable::parse('2026-12-13 11:00:00', 'America/Bogota'));
    $item = collect($this->actingAs($this->owner)->getJson($this->api.'?source='.$this->segment->publicId())->json('items'))->firstWhere('contact.id', $this->contact->publicId());
    expect($item['policy']['status'])->toBe('defer')->and($item['policy']['until'])->not->toBeNull();
    $this->actingAs($this->owner)->postJson($this->api.'/send', ['source' => $this->segment->publicId(), 'contact' => $this->contact->publicId(), 'text' => 'Hola Ana', 'client_id' => (string) Str::uuid()])
        ->assertStatus(409)->assertJsonPath('status', 'deferred');
});

it('sin WhatsApp ni correo conectados, dice que falta conectar el canal y no que la persona no los tiene (0.59.0)', function () {
    $sinDatos = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Sin datos']));
    oneByOneMembers($this, [$this->contact, $sinDatos]);
    ($this->in)(fn () => ChannelAccount::query()->update(['status' => 'disconnected']));

    $items = collect($this->actingAs($this->owner)->getJson($this->api.'?source='.$this->segment->publicId())->assertOk()->json('items'))->keyBy('contact.id');
    expect($items[$this->contact->publicId()]['reach'])->toBe(['mode' => 'none', 'channel' => null, 'reason' => 'no_account'])
        ->and($items[$sinDatos->publicId()]['reach']['reason'])->toBe('no_channel');
    $this->actingAs($this->owner)->postJson($this->api.'/send', ['source' => $this->segment->publicId(), 'contact' => $this->contact->publicId(), 'text' => 'Hola', 'client_id' => (string) Str::uuid()])
        ->assertStatus(422)->assertJsonPath('reason', 'no_account')
        ->assertJsonPath('message', 'Tu negocio todavía no tiene WhatsApp ni correo conectados: conéctalos en Conexiones para escribirle desde aquí.');
});
