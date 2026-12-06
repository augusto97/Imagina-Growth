<?php

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactRelationshipType;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Data\ClassificationContext;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Leads/LeadsHelpers.php';

/*
 * Tipos de contacto propios (0.11.0, modulos.md M03): además de cliente, familia, equipo y proveedor, cada negocio crea
 * los suyos y decide sus cuatro opciones (cuenta como cliente, marketing, IA y avisos).
 */

beforeEach(function () {
    leadsSetUp($this);
    $this->api = "/api/w/{$this->ws->publicId()}";
});

function rtypeContact($test, string $email, ?string $relationship = null): Contact
{
    return leadsContact($test, ['email' => $email, 'email_bidx' => BlindIndex::email($test->ws->id, $email), 'relationship' => $relationship]);
}

function rtypeAccount($test, string $channel = 'whatsapp'): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('channel_accounts')->insert(['id' => $id, 'workspace_id' => $test->ws->id, 'channel' => $channel, 'provider' => $channel === 'whatsapp' ? 'meta_cloud' : 'ses',
        'display_name' => 'Cuenta', 'status' => 'active', 'is_default' => true, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function rtypeChat($test, Contact $contact, string $account): Conversation
{
    return leadsRun($test, fn () => Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account,
        'status' => 'open', 'last_message_at' => now(), 'unread_count' => 1, 'ai_mode' => 'auto']));
}

/** @param array<string, mixed> $body */
function rtypeCreate($test, array $body): array
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/contacts/relationship-types", $body + ['icon' => 'truck', 'business' => false, 'marketing' => false, 'ai' => false, 'alerts' => false])
        ->assertCreated()->json();
}

it('crea, lista, cambia y borra un tipo propio; al borrarlo sus contactos quedan sin marcar', function () {
    $type = rtypeCreate($this, ['name' => '  Distribuidor  ', 'business' => true, 'alerts' => true]);
    expect($type)->toMatchArray(['builtin' => false, 'name' => 'Distribuidor', 'icon' => 'truck', 'business' => true, 'marketing' => false, 'ai' => false, 'alerts' => true, 'contacts' => 0])
        ->and($type['key'])->toMatch('/^c_[a-z0-9]{10}$/');

    $ana = rtypeContact($this, 'ana@distribuciones.co');
    $this->actingAs($this->owner)->putJson("{$this->api}/contacts/{$ana->publicId()}/relationship", ['relationship' => $type['key']])
        ->assertOk()->assertJson(['relationship' => $type['key'], 'dismissed_leads' => 0]);

    $list = $this->actingAs($this->owner)->getJson("{$this->api}/contacts/relationship-types")->assertOk();
    expect(collect($list->json('data'))->pluck('key')->all())->toBe(['customer', 'personal', 'team', 'supplier', $type['key']])
        ->and($list->json('data.1'))->toMatchArray(['key' => 'personal', 'builtin' => true, 'business' => false, 'ai' => false])
        ->and($list->json('data.4.contacts'))->toBe(1)
        ->and($list->json('can_manage'))->toBeTrue()
        ->and($list->json('icons'))->toBe(ContactRelationshipType::ICONS);

    // Mismo nombre (sin importar mayúsculas): no.
    $this->actingAs($this->owner)->postJson("{$this->api}/contacts/relationship-types", ['name' => 'distribuidor', 'business' => true, 'marketing' => true, 'ai' => true, 'alerts' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->actingAs($this->owner)->patchJson("{$this->api}/contacts/relationship-types/{$type['key']}", ['name' => 'Mayorista', 'icon' => 'store', 'business' => true, 'marketing' => true, 'ai' => true, 'alerts' => true])
        ->assertOk()->assertJson(['key' => $type['key'], 'name' => 'Mayorista', 'icon' => 'store', 'marketing' => true, 'contacts' => 1]);

    $this->actingAs($this->owner)->deleteJson("{$this->api}/contacts/relationship-types/{$type['key']}")->assertOk()->assertJson(['released' => 1]);
    expect($ana->fresh()->relationship)->toBeNull()
        ->and(DB::table('contact_relationship_types')->count())->toBe(0)
        ->and(DB::table('audit_logs')->whereIn('action', ['contact.relationship_type_created', 'contact.relationship_type_updated', 'contact.relationship_type_deleted'])->count())->toBe(3);
    // La clave borrada ya no se puede usar.
    $this->actingAs($this->owner)->putJson("{$this->api}/contacts/{$ana->publicId()}/relationship", ['relationship' => $type['key']])->assertUnprocessable();
});

it('el equipo ve los tipos para marcar contactos, pero solo dueño y administración los crean, cambian o borran', function () {
    $type = rtypeCreate($this, ['name' => 'Aliado']);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);

    $seen = $this->actingAs($agent)->getJson("{$this->api}/contacts/relationship-types")->assertOk();
    expect($seen->json('can_manage'))->toBeFalse()->and(collect($seen->json('data'))->pluck('name')->filter()->values()->all())->toBe(['Aliado']);
    $this->actingAs($agent)->postJson("{$this->api}/contacts/relationship-types", ['name' => 'Otro', 'business' => true, 'marketing' => true, 'ai' => true, 'alerts' => true])->assertForbidden();
    $this->actingAs($agent)->patchJson("{$this->api}/contacts/relationship-types/{$type['key']}", ['name' => 'X', 'business' => true, 'marketing' => true, 'ai' => true, 'alerts' => true])->assertForbidden();
    $this->actingAs($agent)->deleteJson("{$this->api}/contacts/relationship-types/{$type['key']}")->assertForbidden();
    $this->actingAs($viewer)->postJson("{$this->api}/contacts/relationship-types", ['name' => 'Otro', 'business' => true, 'marketing' => true, 'ai' => true, 'alerts' => true])->assertForbidden();

    $this->actingAs($admin)->postJson("{$this->api}/contacts/relationship-types", ['name' => 'Exalumno', 'business' => true, 'marketing' => true, 'ai' => true, 'alerts' => true])->assertCreated();
    // Validación: nombre corto, ícono que no existe y opciones obligatorias.
    $this->actingAs($this->owner)->postJson("{$this->api}/contacts/relationship-types", ['name' => 'A', 'icon' => 'skull'])
        ->assertUnprocessable()->assertJsonValidationErrors(['name', 'icon', 'business', 'marketing', 'ai', 'alerts']);
});

it('cada espacio de trabajo tiene sus tipos: una clave de otro no sirve ni se ve', function () {
    $type = rtypeCreate($this, ['name' => 'Aliado']);
    $other = $this->userWith2fa(['name' => 'Otra', 'email' => 'otra@negocio.co']);
    $ws2 = $this->workspaceFor($other, 'Otro negocio');
    $api2 = "/api/w/{$ws2->publicId()}";
    $theirs = app(CurrentWorkspace::class)->run($ws2, fn () => Contact::query()->create([
        'workspace_id' => $ws2->id, 'email' => 'luis@otro.co', 'email_bidx' => BlindIndex::email($ws2->id, 'luis@otro.co'), 'first_name' => 'Luis', 'country' => 'CO',
    ]));

    expect(collect($this->actingAs($other)->getJson("{$api2}/contacts/relationship-types")->assertOk()->json('data'))->pluck('key')->all())
        ->toBe(['customer', 'personal', 'team', 'supplier']);
    $this->actingAs($other)->putJson("{$api2}/contacts/{$theirs->publicId()}/relationship", ['relationship' => $type['key']])->assertUnprocessable();
    $this->actingAs($other)->patchJson("{$api2}/contacts/relationship-types/{$type['key']}", ['name' => 'Mío', 'business' => true, 'marketing' => true, 'ai' => true, 'alerts' => true])->assertNotFound();
    $this->actingAs($other)->deleteJson("{$api2}/contacts/relationship-types/{$type['key']}")->assertNotFound();
    expect(DB::table('contact_relationship_types')->where('key', $type['key'])->value('name'))->toBe('Aliado');
});

it('un tipo que no es cliente saca del embudo su lead abierto y va a «No son clientes» en la bandeja', function () {
    $type = rtypeCreate($this, ['name' => 'Aliado']);
    $wa = rtypeAccount($this);
    $ally = rtypeContact($this, 'socio@aliados.co');
    leadsRun($this, fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $ally->id, 'stage' => 'new', 'origin' => 'whatsapp',
        'score' => 15, 'temperature' => 'cold', 'score_reasons' => [], 'last_activity_at' => now()]));
    $allyChat = rtypeChat($this, $ally, $wa);
    $client = rtypeChat($this, rtypeContact($this, 'cliente@empresa.co'), $wa);

    $this->actingAs($this->owner)->putJson("{$this->api}/contacts/{$ally->publicId()}/relationship", ['relationship' => $type['key']])
        ->assertOk()->assertJson(['dismissed_leads' => 1]);
    expect(leadsRun($this, fn () => Lead::query()->count()))->toBe(0);

    $all = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations")->assertOk();
    expect(collect($all->json('data'))->pluck('id')->all())->toBe([$client->publicId()])->and($all->json('counts.personal'))->toBe(1);
    $personal = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations?view=personal")->assertOk();
    expect(collect($personal->json('data'))->pluck('id')->all())->toBe([$allyChat->publicId()])
        ->and($personal->json('data.0.contact.relationship'))->toBe($type['key']);

    // Si el negocio decide que sí cuenta como cliente, el chat vuelve a la bandeja normal en el momento.
    $this->actingAs($this->owner)->patchJson("{$this->api}/contacts/relationship-types/{$type['key']}", ['name' => 'Aliado', 'business' => true, 'marketing' => false, 'ai' => false, 'alerts' => false])->assertOk();
    $after = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations")->assertOk();
    expect(collect($after->json('data'))->pluck('id')->sort()->values()->all())->toBe(collect([$client->publicId(), $allyChat->publicId()])->sort()->values()->all())
        ->and($after->json('counts.personal'))->toBe(0);
});

it('el marketing y la IA siguen las opciones del tipo, aunque cuente como cliente', function () {
    $distributor = rtypeCreate($this, ['name' => 'Distribuidor', 'business' => true, 'marketing' => false, 'ai' => false, 'alerts' => true]);
    $alumni = rtypeCreate($this, ['name' => 'Exalumno', 'business' => false, 'marketing' => true, 'ai' => true, 'alerts' => false]);
    $email = rtypeAccount($this, 'email');
    $policy = app(SendPolicy::class);
    $at = CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota')->utc();
    $check = fn (Contact $c, MessageKind $kind) => leadsRun($this, fn () => $policy->check(new PolicyRequest($this->ws, $c->fresh(), Channel::Email, $kind, 'campaign',
        ChannelAccount::query()->find($email), $at)));
    $d = rtypeContact($this, 'compras@distribuidor.co', $distributor['key']);
    $a = rtypeContact($this, 'exalumno@colegio.co', $alumni['key']);
    expect($check($d, MessageKind::Marketing)->reason)->toBe(PolicyDecision::NOT_CUSTOMER)
        ->and($check($d, MessageKind::Transactional)->allowed())->toBeTrue()
        ->and($check($a, MessageKind::Marketing)->reason)->not->toBe(PolicyDecision::NOT_CUSTOMER);

    leadsRun($this, function () use ($distributor, $alumni) {
        expect(ContactRelationship::flags($distributor['key']))->toBe(['business' => true, 'marketing' => false, 'ai' => false, 'alerts' => true])
            ->and(ContactRelationship::keysWithout('ai'))->toContain($distributor['key'])->not->toContain($alumni['key'])
            ->and(ContactRelationship::keysWithout('business'))->toBe(['personal', 'team', 'supplier', $alumni['key']])
            // Una clave que ya no existe cuenta como sin marcar.
            ->and(ContactRelationship::flags('c_noexiste01'))->toBe(['business' => true, 'marketing' => true, 'ai' => true, 'alerts' => true]);
    });

    $calls = new ArrayObject;
    app()->instance(ConversationAgent::class, new class($calls) implements ConversationAgent
    {
        public function __construct(private ArrayObject $calls) {}

        public function onInbound(Conversation $conversation, Message $inbound): void
        {
            $this->calls[] = $conversation->id;
        }

        public function suggest(Conversation $conversation, ?Message $message = null): ?string
        {
            return null;
        }
    });
    $wa = rtypeAccount($this);
    $run = function (Contact $contact) use ($wa): string {
        $chat = rtypeChat($this, $contact, $wa);
        $message = leadsRun($this, fn () => Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'conversation_id' => $chat->id,
            'channel' => 'whatsapp', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'delivered', 'payload' => ['text' => 'hola']]));
        leadsRun($this, fn () => app()->call([new RunConversationAgent($this->ws->id, $chat->id, $message->id), 'handle']));

        return $chat->id;
    };
    $run($d);
    $alumniChat = $run($a);
    expect($calls->getArrayCopy())->toBe([$alumniChat]);
});

it('el clasificador lee el nombre del tipo, no su clave', function () {
    $type = rtypeCreate($this, ['name' => 'Distribuidor', 'business' => true]);
    $contact = rtypeContact($this, 'compras@distribuidor.co', $type['key']);
    $context = leadsRun($this, fn () => ClassificationContext::for(null, $contact->fresh()));
    expect($context->contact['relacion'])->toBe('Distribuidor');
});

it('hasta 20 tipos propios por espacio de trabajo', function () {
    leadsRun($this, function () {
        foreach (range(1, ContactRelationshipType::MAX) as $i) {
            ContactRelationshipType::query()->create(['workspace_id' => $this->ws->id, 'key' => 'c_'.str_pad((string) $i, 10, 'x'), 'name' => "Tipo {$i}", 'icon' => 'tag',
                'is_business' => true, 'marketing' => true, 'ai_replies' => true, 'alerts' => true, 'position' => $i]);
        }
    });
    $this->actingAs($this->owner)->postJson("{$this->api}/contacts/relationship-types", ['name' => 'Uno más', 'business' => true, 'marketing' => true, 'ai' => true, 'alerts' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('name');
});
