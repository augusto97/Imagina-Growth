<?php

use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactName;
use App\Domain\Contacts\Support\PhoneContact;
use App\Domain\Identity\IdentityInput;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Messaging\Calls\Jobs\RejectUnansweredCall;
use App\Domain\Messaging\Calls\Jobs\RingEveryone;
use App\Domain\Messaging\Calls\Realtime\CallSignal;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSignature;
use App\Domain\Messaging\Coexistence\BusinessAppContacts;
use App\Domain\Messaging\Jobs\FillImaginaWhatsNames;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * El nombre del perfil de WhatsApp (0.36.3, ContactName): Meta (`contacts[].profile.name`) e Imagina Whats (`sender`)
 * mandan con cada mensaje el nombre que la persona puso en su WhatsApp. Llena el contacto sin nombre como provisional,
 * nunca pisa uno de verdad, y un nombre de verdad (pedido, formulario, el equipo, la libreta) lo reemplaza. Los
 * contactos de antes de Imagina Whats se llenan con `igr:imagina-whats:names`.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    config(['igr-messaging.imagina_whats.url' => 'https://whats.test']);
    $this->in = fn (callable $cb) => app(CurrentWorkspace::class)->run($this->ws, $cb);
    $this->iwPages = [];
    $this->iwError = null;
    Http::fake([
        'graph.test/*' => Http::response(['success' => true, 'messages' => [['id' => 'wamid.OUT1']]]),
        'whats.test/*' => function (HttpRequest $r) {
            if (parse_url($r->url(), PHP_URL_PATH) !== '/api/v1/messages') {
                return Http::response(['error' => ['code' => 'not_found', 'message' => 'No existe']], 404);
            }
            if ($this->iwError !== null) {
                return $this->iwError;
            }
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
            $page = (int) ($query['cursor'] ?? 0);

            return Http::response(['data' => $this->iwPages[$page] ?? [], 'meta' => ['next_cursor' => isset($this->iwPages[$page + 1]) ? (string) ($page + 1) : null]]);
        },
    ]);
});

function pnMeta($test, string $from, ?string $name, string $id = 'wamid.IN1')
{
    $value = ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => $name !== null ? [['wa_id' => ltrim($from, '+'), 'profile' => ['name' => $name]]] : [],
        'messages' => [['from' => ltrim($from, '+'), 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => 'Hola']]]];
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => $value]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], $body);
}

function pnContact($test, string $e164): ?Contact
{
    return ($test->in)(fn () => PhoneContact::find($test->ws, $e164)?->refresh());
}

function pnIwAccount($test): ChannelAccount
{
    return ($test->in)(fn () => ChannelAccount::query()->create([
        'workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Ventas', 'status' => 'active',
        'external_id' => '7', 'identity' => '+573105550000', 'config' => ['api_key' => 'iw-clave-de-prueba', 'wa_account_id' => '7', 'webhook_id' => '31', 'webhook_secret' => 'sec-iw'],
    ]));
}

function pnNameless($test, string $e164): Contact
{
    return ($test->in)(fn () => Contact::query()->create([
        'workspace_id' => $test->ws->id, 'phone' => $e164, 'phone_bidx' => BlindIndex::phone($test->ws->id, $e164), 'country' => 'CO', 'lifecycle_stage' => 'lead',
    ]));
}

it('limpia el nombre del perfil: sin teléfonos, identificadores ni caracteres invisibles', function () {
    expect(ContactName::clean('  Laura   Gómez '))->toBe('Laura Gómez')
        ->and(ContactName::clean('~Mari ✨'))->toBe('Mari ✨')
        ->and(ContactName::clean("Pe\u{200B}dro\u{202E}"))->toBe('Pedro')
        ->and(ContactName::clean('+57 300 123 4567'))->toBeNull()
        ->and(ContactName::clean('573001234567'))->toBeNull()
        ->and(ContactName::clean('573001234567@s.whatsapp.net'))->toBeNull()
        ->and(ContactName::clean('🙂🙂'))->toBeNull()
        ->and(ContactName::clean('.'))->toBeNull()
        ->and(ContactName::clean(''))->toBeNull()
        ->and(ContactName::clean(null))->toBeNull()
        ->and(ContactName::clean('Tienda 24/7'))->toBe('Tienda 24/7')
        ->and(mb_strlen((string) ContactName::clean(str_repeat('a', 300))))->toBe(ContactName::PROFILE_MAX);
});

it('Meta: quien escribe por primera vez queda con el nombre de su WhatsApp, provisional y buscable', function () {
    pnMeta($this, '+573009998877', 'Laura Gómez Ruiz')->assertOk();

    $contact = pnContact($this, '+573009998877');
    expect($contact)->not->toBeNull()
        ->and($contact->first_name)->toBe('Laura')
        ->and($contact->last_name)->toBe('Gómez Ruiz')
        ->and($contact->name_source)->toBe(ContactName::WHATSAPP_PROFILE)
        ->and($contact->name_prefix_bidx)->toBe(IdentityResolver::namePrefixes($this->ws->id, 'Laura Gómez Ruiz'));

    // Cambió su nombre en WhatsApp: el provisional se actualiza con el siguiente mensaje.
    pnMeta($this, '+573009998877', 'Lau', 'wamid.IN2')->assertOk();
    $contact = pnContact($this, '+573009998877');
    expect($contact->first_name)->toBe('Lau')->and($contact->last_name)->toBeNull()->and($contact->name_source)->toBe(ContactName::WHATSAPP_PROFILE);

    // Sin nombre o con uno que no sirve, no se toca lo que había.
    pnMeta($this, '+573009998877', null, 'wamid.IN3')->assertOk();
    pnMeta($this, '+573009998877', '+57 300 999 8877', 'wamid.IN4')->assertOk();
    expect(pnContact($this, '+573009998877')->first_name)->toBe('Lau');
});

it('Meta: nunca pisa un nombre de verdad', function () {
    // Ana ya existe (la tienda o el equipo le pusieron el nombre).
    pnMeta($this, '+573001234567', 'Anita 💕')->assertOk();

    $contact = pnContact($this, '+573001234567');
    expect($contact->id)->toBe($this->contact->id)->and($contact->first_name)->toBe('Ana')->and($contact->name_source)->toBeNull();
});

it('Imagina Whats: el `sender` del mensaje llena el nombre', function () {
    $account = pnIwAccount($this);
    $body = json_encode(['id' => (string) Str::uuid(), 'sent_at' => now()->toIso8601String(), 'event' => 'wa.message.received', 'payload' => [
        'id' => 9101, 'channel' => 'wa', 'direction' => 'in', 'from' => '+573114445566', 'to' => '+573105550000', 'sender' => 'Carlos Pérez',
        'body' => 'Hola, ¿tienen envíos?', 'type' => 'text', 'status' => 'received', 'attachments' => [], 'created_at' => '2026-11-17T09:58:00-05:00']]);
    $this->call('POST', '/webhooks/imagina-whats/'.$account->publicId(), [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => ImaginaWhatsSignature::sign((string) $body, 'sec-iw'),
    ], (string) $body)->assertOk();

    $contact = pnContact($this, '+573114445566');
    expect($contact->first_name)->toBe('Carlos')->and($contact->last_name)->toBe('Pérez')->and($contact->name_source)->toBe(ContactName::WHATSAPP_PROFILE);
});

it('una llamada de WhatsApp también trae el nombre', function () {
    config(['igr-messaging.meta.calls.enabled' => true]);
    ($this->in)(function () {
        $this->wa->forceFill(['messaging_limit_tier' => 'TIER_2K'])->save();
        CallingAccount::remember($this->wa, ['enabled' => true]);
    });
    Bus::fake([RingEveryone::class, RejectUnansweredCall::class]);
    Event::fake([CallSignal::class]);
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [[
        'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
            'contacts' => [['profile' => ['name' => 'Pedro Ruiz'], 'wa_id' => '573012223344']],
            'calls' => [['id' => 'wacid.N1', 'to' => '573000000000', 'from' => '573012223344', 'event' => 'connect', 'timestamp' => (string) now()->getTimestamp(),
                'direction' => 'USER_INITIATED', 'session' => ['sdp_type' => 'offer', 'sdp' => "v=0\r\ns=-\r\nm=audio 9 UDP/TLS/RTP/SAVPF 111\r\n"]]]],
        'field' => 'calls',
    ]]]]]);
    $this->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], (string) $body)->assertOk();

    expect(pnContact($this, '+573012223344')?->first_name)->toBe('Pedro');
});

it('un nombre de verdad reemplaza al provisional: el pedido, la libreta, el equipo y la fusión', function () {
    // El pedido (IdentityResolver) reemplaza nombre y apellido.
    pnMeta($this, '+573009998877', 'Mari Gómez')->assertOk();
    ($this->in)(fn () => app(IdentityResolver::class)->resolve($this->ws, null, new IdentityInput(phone: '+573009998877', firstName: 'María'), now()));
    $contact = pnContact($this, '+573009998877');
    expect($contact->first_name)->toBe('María')->and($contact->last_name)->toBeNull()->and($contact->name_source)->toBeNull();
    // Ya es de verdad: WhatsApp no lo vuelve a cambiar.
    pnMeta($this, '+573009998877', 'Mari Gómez', 'wamid.IN2')->assertOk();
    expect(pnContact($this, '+573009998877')->first_name)->toBe('María');

    // La libreta del celular (coexistencia) también es un nombre de verdad.
    pnMeta($this, '+573005556677', 'Jhon', 'wamid.IN3')->assertOk();
    ($this->in)(fn () => app(BusinessAppContacts::class)->resolve($this->ws, '573005556677', null, 'John Restrepo', 'John'));
    $contact = pnContact($this, '+573005556677');
    expect($contact->first_name)->toBe('John')->and($contact->last_name)->toBe('Restrepo')->and($contact->name_source)->toBeNull();

    // El equipo lo escribe en el perfil.
    pnMeta($this, '+573007778899', 'Sofi', 'wamid.IN4')->assertOk();
    $sofi = pnContact($this, '+573007778899');
    $this->actingAs($this->owner)->patchJson("/api/w/{$this->ws->publicId()}/contacts/{$sofi->publicId()}", ['first_name' => 'Sofía', 'last_name' => 'Mejía'])->assertOk();
    $sofi = pnContact($this, '+573007778899');
    expect($sofi->first_name)->toBe('Sofía')->and($sofi->name_source)->toBeNull();

    // Fusión: el nombre de verdad del otro gana sobre el provisional del que queda.
    pnMeta($this, '+573001112233', 'Cami ✨', 'wamid.IN5')->assertOk();
    $winner = pnContact($this, '+573001112233');
    $loser = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Camila', 'last_name' => 'Torres', 'country' => 'CO']));
    ($this->in)(fn () => app(MergeContacts::class)->handle($winner, $loser, 'manual'));
    $winner = pnContact($this, '+573001112233');
    expect($winner->first_name)->toBe('Camila')->and($winner->last_name)->toBe('Torres')->and($winner->name_source)->toBeNull();
});

it('trae el nombre de quienes ya escribieron por Imagina Whats, sin crear contactos ni pisar nombres', function () {
    $account = pnIwAccount($this);
    $nameless = pnNameless($this, '+573114445566');
    $other = pnNameless($this, '+573127778899');
    // Del más nuevo al más viejo y en dos páginas: el primero de cada teléfono es su nombre de hoy.
    $this->iwPages = [
        [['id' => 3, 'direction' => 'in', 'from' => '+573114445566', 'sender' => 'Caro Díaz'], ['id' => 2, 'direction' => 'in', 'from' => '+573001234567', 'sender' => 'Anita'],
            ['id' => 1, 'direction' => 'in', 'from' => '120363-555@g.us', 'sender' => 'Alguien del grupo']],
        [['id' => 0, 'direction' => 'in', 'from' => '+573114445566', 'sender' => 'Carolina'], ['id' => -1, 'direction' => 'in', 'from' => '+573127778899', 'sender' => ['name' => 'Tomás']],
            ['id' => -2, 'direction' => 'in', 'from' => '+573990000000', 'sender' => 'Nadie Aquí']],
    ];

    Artisan::call('igr:imagina-whats:names', ['--pending' => true]);

    expect(pnContact($this, '+573114445566')->first_name)->toBe('Caro')
        ->and(pnContact($this, '+573114445566')->last_name)->toBe('Díaz')
        ->and(pnContact($this, '+573127778899')->first_name)->toBe('Tomás')
        ->and(pnContact($this, '+573001234567')->first_name)->toBe('Ana') // nombre de verdad
        ->and(pnContact($this, '+573990000000'))->toBeNull() // no crea contactos
        ->and($nameless->id)->not->toBe($other->id);
    $requests = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'whats.test/api/v1/messages'));
    expect($requests)->toHaveCount(2)
        ->and($requests[0][0]->url())->toContain('direction=in')->toContain('since=')
        ->and($requests[0][0]->header('Authorization')[0])->toBe('Bearer iw-clave-de-prueba')
        ->and($requests[1][0]->url())->toContain('cursor=1');
    expect(($this->in)(fn () => $account->refresh()->config['names_filled_at'] ?? null))->toBeString();

    // Con `--pending` no se repite; sin él, sí.
    Artisan::call('igr:imagina-whats:names', ['--pending' => true]);
    expect(Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'whats.test/api/v1/messages')))->toHaveCount(2);
    Artisan::call('igr:imagina-whats:names');
    expect(Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'whats.test/api/v1/messages')))->toHaveCount(4);
});

it('si Imagina Whats falla, queda pendiente para la próxima vuelta', function () {
    $account = pnIwAccount($this);
    pnNameless($this, '+573114445566');
    $this->iwError = Http::response(['error' => ['code' => 'rate_limited', 'message' => 'Espera']], 429, ['Retry-After' => '30']);

    FillImaginaWhatsNames::dispatchSync($this->ws->id, $account->id);

    expect(pnContact($this, '+573114445566')->first_name)->toBeNull()
        ->and(($this->in)(fn () => $account->refresh()->config['names_filled_at'] ?? null))->toBeNull();
});
