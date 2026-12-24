<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Data\ClassificationContext;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Features\Classifiers\AiInboundClassifier;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Services\Leads\Actions\DismissLead;
use App\Domain\Services\Leads\Models\Lead;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/LeadsHelpers.php';

/*
 * Familia, amigos, equipo y proveedores no son leads (lote 0.4.2): la relación del contacto, sus efectos, la
 * clasificación con contexto, cuándo un chat crea un lead y la revisión de lo que ya salió de los chats.
 */

beforeEach(function () {
    leadsSetUp($this);
    $this->ai = FakeAiGateway::install();
    $this->ai->enabled = false;
    $this->api = "/api/w/{$this->ws->publicId()}";
});

function personalAccount($test, string $channel = 'whatsapp'): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('channel_accounts')->insert(['id' => $id, 'workspace_id' => $test->ws->id, 'channel' => $channel, 'provider' => $channel === 'whatsapp' ? 'meta_cloud' : 'ses',
        'display_name' => 'Cuenta', 'status' => 'active', 'is_default' => true, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function personalChat($test, Contact $contact, string $account, ?string $intent = null, ?float $confidence = null): Conversation
{
    return leadsRun($test, fn () => Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account,
        'status' => 'open', 'intent' => $intent, 'intent_confidence' => $confidence, 'last_message_at' => now(), 'unread_count' => 1]));
}

function personalLead($test, Contact $contact, array $attrs = []): Lead
{
    return leadsRun($test, fn () => Lead::query()->create($attrs + ['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'stage' => 'new',
        'origin' => 'whatsapp', 'score' => 15, 'temperature' => 'cold', 'score_reasons' => [], 'last_activity_at' => now()]));
}

function personalContact($test, string $email, ?string $phone = null, ?string $relationship = null): Contact
{
    return leadsContact($test, ['email' => $email, 'email_bidx' => BlindIndex::email($test->ws->id, $email), 'relationship' => $relationship]
        + ($phone !== null ? ['phone' => $phone, 'phone_bidx' => BlindIndex::phone($test->ws->id, $phone)] : []));
}

it('marca a un familiar como personal: su lead abierto sale del embudo sin contar como perdido, y se puede deshacer', function () {
    $mom = personalContact($this, 'mama@familia.co');
    $open = personalLead($this, $mom);
    $won = personalLead($this, $mom, ['stage' => 'won', 'won_at' => now()->subMonth()]);

    $res = $this->actingAs($this->owner)->putJson("{$this->api}/contacts/{$mom->publicId()}/relationship", ['relationship' => 'personal'])->assertOk();
    expect($res->json())->toMatchArray(['relationship' => 'personal', 'dismissed_leads' => 1])
        ->and(leadsRun($this, fn () => Lead::query()->pluck('id')->all()))->toBe([$won->id])
        ->and($mom->fresh()->relationship_set_by)->toBe($this->owner->id);
    // Fuera del embudo, no perdido: la auditoría guarda el motivo y el origen, sin datos de la persona.
    $audit = DB::table('audit_logs')->where('action', 'lead.dismissed')->first();
    expect($audit->subject_id)->toBe($open->id)->and(json_decode((string) $audit->changes, true))->toMatchArray(['reason' => 'relationship_personal', 'origin' => 'whatsapp'])
        ->and(DB::table('audit_logs')->where('action', 'contact.relationship_changed')->exists())->toBeTrue();
    expect($this->actingAs($this->owner)->getJson("{$this->api}/contacts/{$mom->publicId()}")->json('relationship'))->toBe('personal');

    $this->actingAs($this->owner)->putJson("{$this->api}/contacts/{$mom->publicId()}/relationship", ['relationship' => null])->assertOk()->assertJsonPath('relationship', null);
    expect($mom->fresh()->relationship)->toBeNull();
    $this->actingAs($this->owner)->putJson("{$this->api}/contacts/{$mom->publicId()}/relationship", ['relationship' => 'vecino'])->assertUnprocessable();
});

it('marca en lote por números: los que no son contactos se cuentan aparte y nada cruza a otro espacio de trabajo', function () {
    $brother = personalContact($this, 'hermano@familia.co', '+573001112233');
    $client = personalContact($this, 'cliente@empresa.co', '+573004445566');
    $otherOwner = $this->userWith2fa();
    $other = $this->workspaceFor($otherOwner, 'Otra tienda');
    $foreign = app(CurrentWorkspace::class)->run($other, fn () => Contact::query()->create(['workspace_id' => $other->id,
        'phone' => '+573001112233', 'phone_bidx' => BlindIndex::phone($other->id, '+573001112233')]));

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/contacts/relationship", ['relationship' => 'team', 'phones' => ['300 111 2233', '3009998877', 'abc']])->assertOk();
    expect($res->json())->toMatchArray(['updated' => 1, 'phones_not_found' => 1, 'phones_invalid' => 1])
        ->and($brother->fresh()->relationship)->toBe('team')
        ->and($client->fresh()->relationship)->toBeNull()
        ->and(app(CurrentWorkspace::class)->run($other, fn () => $foreign->fresh()->relationship))->toBeNull();
    $this->actingAs($this->owner)->postJson("{$this->api}/contacts/relationship", ['relationship' => 'team', 'contact_ids' => [$client->publicId()]])->assertOk()->assertJsonPath('updated', 1);
    $this->actingAs($this->owner)->postJson("{$this->api}/contacts/relationship", ['relationship' => 'team'])->assertUnprocessable();
});

it('un chat crea lead solo con una compra clara, nunca de familia o amigos', function () {
    $wa = personalAccount($this);
    $friend = personalContact($this, 'amigo@familia.co', null, 'personal');
    $client = personalContact($this, 'cliente@empresa.co');
    $doubtful = personalContact($this, 'quiza@empresa.co');

    personalChat($this, $friend, $wa, 'purchase', 0.95);
    personalChat($this, $doubtful, $wa, 'purchase', 0.5);
    expect(leadsAll($this))->toHaveCount(0);

    $chat = personalChat($this, $client, $wa);
    leadsRun($this, fn () => $chat->forceFill(['intent' => 'purchase', 'intent_confidence' => 0.9])->save());
    expect(leadsAll($this)->pluck('contact_id')->all())->toBe([$client->id]);
});

it('en «sugerir» el chat queda por confirmar: «Es lead» lo crea y «No es lead» marca la relación', function () {
    $this->actingAs($this->owner)->putJson("{$this->api}/leads/settings", ['chat_leads' => 'suggest'])->assertOk();
    expect($this->actingAs($this->owner)->getJson("{$this->api}/leads/settings")->json())->toMatchArray(['chat_leads' => 'suggest', 'whatsapp_leads' => true]);
    $wa = personalAccount($this);
    $client = personalContact($this, 'cliente@empresa.co');
    $cousin = personalContact($this, 'primo@familia.co');
    $c1 = personalChat($this, $client, $wa);
    $c2 = personalChat($this, $cousin, $wa);
    leadsRun($this, function () use ($c1, $c2): void {
        $c1->forceFill(['intent' => 'purchase', 'intent_confidence' => 0.9])->save();
        $c2->forceFill(['intent' => 'purchase', 'intent_confidence' => 0.8])->save();
    });
    expect(leadsAll($this))->toHaveCount(0);

    $review = $this->actingAs($this->owner)->getJson("{$this->api}/leads/review")->assertOk();
    expect(collect($review->json('suggested'))->pluck('conversation_id')->sort()->values()->all())->toBe(collect([$c1->publicId(), $c2->publicId()])->sort()->values()->all());

    $this->actingAs($this->owner)->postJson("{$this->api}/leads/review/confirm", ['conversation_id' => $c1->publicId()])->assertCreated();
    expect(leadsAll($this)->pluck('contact_id')->all())->toBe([$client->id])->and($client->fresh()->relationship)->toBe('customer');

    $this->actingAs($this->owner)->postJson("{$this->api}/leads/review/dismiss", ['relationship' => 'personal', 'conversation_ids' => [$c2->publicId()]])->assertOk()->assertJsonPath('contacts', 1);
    expect($cousin->fresh()->relationship)->toBe('personal')
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/leads/review")->json('suggested'))->toBe([]);

    $this->actingAs($this->owner)->putJson("{$this->api}/leads/settings", ['chat_leads' => 'off'])->assertOk();
    expect($this->actingAs($this->owner)->getJson("{$this->api}/leads/settings")->json())->toMatchArray(['chat_leads' => 'off', 'whatsapp_leads' => false]);
});

it('la revisión lista los leads de chats con señales débiles y «No es un lead» los saca del embudo', function () {
    $wa = personalAccount($this);
    $aunt = personalContact($this, 'tia@familia.co');
    $book = personalContact($this, 'libreta@familia.co');
    leadsRun($this, fn () => $book->forceFill(['first_source' => ['channel' => 'whatsapp', 'via' => 'whatsapp_business_app']])->save());
    $buyer = personalContact($this, 'compra@empresa.co');
    $weak = personalLead($this, $aunt, ['origin_ref' => personalChat($this, $aunt, $wa, 'other')->id]);
    $phonebook = personalLead($this, $book, ['origin_ref' => personalChat($this, $book, $wa, 'purchase', 0.9)->id]);
    personalLead($this, $buyer, ['origin_ref' => personalChat($this, $buyer, $wa, 'purchase', 0.9)->id]);

    $review = collect($this->actingAs($this->owner)->getJson("{$this->api}/leads/review")->assertOk()->json('weak'))->keyBy('lead_id');
    expect($review->keys()->sort()->values()->all())->toBe(collect([$weak->publicId(), $phonebook->publicId()])->sort()->values()->all())
        ->and($review[$weak->publicId()]['reasons'])->toBe(['no_purchase_intent'])
        ->and($review[$phonebook->publicId()]['reasons'])->toBe(['from_phonebook']);

    // «Sí es lead»: marcarlo como cliente lo quita de la revisión y el lead sigue en el embudo.
    $this->actingAs($this->owner)->putJson("{$this->api}/contacts/{$book->publicId()}/relationship", ['relationship' => 'customer'])->assertOk();
    expect(collect($this->actingAs($this->owner)->getJson("{$this->api}/leads/review")->json('weak'))->pluck('lead_id')->all())->toBe([$weak->publicId()])
        ->and(leadsAll($this)->count())->toBe(3);
    $this->actingAs($this->owner)->putJson("{$this->api}/contacts/{$book->publicId()}/relationship", ['relationship' => null])->assertOk();

    // Sin relación: solo sale este lead. Con relación: se marca el contacto.
    $this->actingAs($this->owner)->postJson("{$this->api}/leads/{$weak->publicId()}/not-a-lead", [])->assertOk()->assertJsonPath('relationship', null);
    expect($aunt->fresh()->relationship)->toBeNull();
    $this->actingAs($this->owner)->postJson("{$this->api}/leads/{$phonebook->publicId()}/not-a-lead", ['relationship' => 'personal'])->assertOk();
    expect($book->fresh()->relationship)->toBe('personal')->and(leadsAll($this)->pluck('contact_id')->all())->toBe([$buyer->id]);
});

it('el agente de ventas no atiende a familia ni amigos, ni una charla personal', function () {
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
    $wa = personalAccount($this);
    $run = function (Contact $contact, ?string $intent) use ($wa): string {
        // Leído con su contexto, seguro (0.84.0): una palabra que suena a familia ya no basta para callar a la IA.
        $chat = personalChat($this, $contact, $wa, $intent, 0.9);
        leadsRun($this, fn () => $chat->forceFill(['ai_mode' => 'auto'])->save());
        $message = leadsRun($this, fn () => Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'conversation_id' => $chat->id,
            'channel' => 'whatsapp', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'delivered', 'payload' => ['text' => 'hola']]));
        leadsRun($this, fn () => app()->call([new RunConversationAgent($this->ws->id, $chat->id, $message->id), 'handle']));

        return $chat->id;
    };
    $run(personalContact($this, 'papa@familia.co', null, 'personal'), 'purchase');
    $run(personalContact($this, 'charla@empresa.co'), 'personal');
    $client = $run(personalContact($this, 'cliente@empresa.co'), 'purchase');
    expect($calls->getArrayCopy())->toBe([$client]);
});

it('no reciben marketing; lo transaccional sí', function () {
    $email = personalAccount($this, 'email');
    $friend = personalContact($this, 'amiga@familia.co', null, 'personal');
    $policy = app(SendPolicy::class);
    $at = CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota')->utc();
    $check = fn (MessageKind $kind) => leadsRun($this, fn () => $policy->check(new PolicyRequest($this->ws, $friend->fresh(), Channel::Email, $kind, 'campaign',
        ChannelAccount::query()->find($email), $at)));
    expect($check(MessageKind::Marketing)->reason)->toBe(PolicyDecision::NOT_CUSTOMER)
        ->and($check(MessageKind::Transactional)->allowed())->toBeTrue();
});

it('la bandeja pone aparte a familia y amigos: no cuentan en «Sin asignar» ni en la primera respuesta', function () {
    $wa = personalAccount($this);
    $friend = personalChat($this, personalContact($this, 'amigo@familia.co', null, 'personal'), $wa);
    $client = personalChat($this, personalContact($this, 'cliente@empresa.co'), $wa);

    $all = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations")->assertOk();
    expect(collect($all->json('data'))->pluck('id')->all())->toBe([$client->publicId()])
        ->and($all->json('counts'))->toMatchArray(['unassigned' => 1, 'personal' => 1]);
    $personal = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations?view=personal")->assertOk();
    expect(collect($personal->json('data'))->pluck('id')->all())->toBe([$friend->publicId()])
        ->and($personal->json('data.0.contact.relationship'))->toBe('personal');
});

it('el clasificador por palabras no toma la charla de la familia por una compra', function (string $text, string $intent, ?string $relationship = null) {
    $context = $relationship !== null ? new ClassificationContext([], ['relacion' => $relationship]) : null;
    expect((new HeuristicInboundClassifier)->classify('ws', $text, $context)->intent)->toBe($intent);
})->with([
    'familia' => ['Hola mamá, ¿cómo estás? Ya llegué a la casa', 'personal'],
    'amigo' => ['Quiubo parce, ¿nos vemos el sábado?', 'personal'],
    'vale y quiero sueltos' => ['Vale mija, quiero verte el domingo', 'personal'],
    'vale sin más' => ['Vale, ahí te aviso', 'other'],
    'saludo solo' => ['Hola, buenas tardes', 'other'],
    'cliente nuevo' => ['Hola, ¿cuánto cuesta el blanqueamiento?', 'purchase'],
    'cliente para la mamá' => ['Es para mi mamá, ¿tienen disponible la talla M?', 'purchase'],
    'cliente que vuelve' => ['Quiero comprar otra vez el mismo kit', 'purchase'],
    'soporte' => ['¿Cuándo llega mi pedido?', 'support'],
    'marcado personal' => ['¿Cuánto cuesta?', 'personal', 'personal'],
]);

it('la IA clasifica con las últimas líneas de la conversación y los hechos del contacto, sin teléfonos ni correos', function () {
    $this->ai->enabled = true;
    $this->ai->replyJson(['intent' => 'personal', 'sentiment' => 'positive', 'confidence' => 0.92]);
    $context = new ClassificationContext(
        [['from' => 'cliente', 'text' => 'Mija, ¿vienes a almorzar el domingo?'], ['from' => 'negocio', 'text' => 'Sí mamá, llego a la 1']],
        ['relacion' => null, 'pedidos' => 0, 'citas' => 0, 'leads' => 0, 'llego_por' => 'whatsapp', 'de_la_libreta_de_whatsapp_business' => true],
    );
    $result = app(AiInboundClassifier::class)->classify($this->ws->id, '¿Cuánto vale el pasaje? escríbeme al 3001234567', $context);

    expect($result->intent)->toBe('personal')->and($result->confidence)->toBe(0.92);
    $prompt = json_encode($this->ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE);
    expect($prompt)->toContain('vienes a almorzar el domingo')->toContain('de_la_libreta_de_whatsapp_business')
        ->not->toContain('3001234567');
});

it('al quitar un lead del embudo, lo que ya pagó sigue sumando y nada queda nombrando uno que no está', function () {
    $lead = personalLead($this, personalContact($this, 'mama@familia.co'));
    DB::table('payment_links')->insert(['id' => strtolower((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $lead->contact_id, 'lead_id' => $lead->id, 'provider' => 'manual', 'concept' => 'Anticipo',
        'amount' => 100000, 'currency' => 'COP', 'status' => 'paid', 'paid_at' => now(), 'paid_amount' => 100000, 'counts_in' => 'lead', 'created_at' => now(), 'updated_at' => now()]);
    $sum = fn (): float => (float) MoneyGenerated::linkCharges($this->ws->id, now()->subDay()->toImmutable(), now()->addDay()->toImmutable())->sum('paid_amount');
    expect($sum())->toBe(100000.0);
    leadsRun($this, fn () => app(DismissLead::class)->handle($lead, 'not_a_lead'));
    expect($sum())->toBe(100000.0)->and(DB::table('payment_links')->sole()->lead_id)->toBeNull();

    // Una tabla nueva que nombre un lead dice aquí qué pasa con ella.
    $tables = DB::table('information_schema.columns')->where('table_schema', DB::getDatabaseName())->where('column_name', 'lead_id')->pluck('table_name')->all();
    expect($tables)->toEqualCanonicalizing([...DismissLead::REFERENCES, 'lead_activities', 'lead_assistant_marks', 'lead_tasks', 'lead_files', 'lead_import_rows']);
});
