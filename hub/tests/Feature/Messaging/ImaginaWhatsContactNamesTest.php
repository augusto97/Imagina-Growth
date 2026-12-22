<?php

use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactName;
use App\Domain\Contacts\Support\PhoneContact;
use App\Domain\Identity\IdentityInput;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsContactNames;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSignature;
use App\Domain\Messaging\Jobs\FillImaginaWhatsContactNames;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * El nombre con el que el negocio guardó a cada persona en sus contactos de Imagina Whats (0.36.4,
 * ImaginaWhatsContactNames): se lee con el permiso opcional `contacts.view`, va por encima del nombre del perfil y un
 * nombre de verdad lo reemplaza. Se busca después de un entrante y cada hora; sin el permiso se conecta igual, el panel
 * lo dice y no se insiste.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    config(['igr-messaging.imagina_whats.url' => 'https://whats.test']);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $cb) => app(CurrentWorkspace::class)->run($this->ws, $cb);
    Sleep::fake();
    $this->iw = new ArrayObject([
        'abilities' => ['account.view', 'wa.send', 'wa.read', 'wa.accounts.view', 'webhooks.view', 'webhooks.manage', 'contacts.view'],
        'book' => [], 'lookup_error' => null,
    ]);
    $iw = $this->iw;
    Http::fake(['whats.test/*' => function (HttpRequest $r) use ($iw) {
        $path = parse_url($r->url(), PHP_URL_PATH);
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);

        return match (true) {
            $path === '/api/v1/contacts/lookup' && $iw['lookup_error'] !== null => $iw['lookup_error'],
            $path === '/api/v1/contacts/lookup' && isset($iw['book'][$query['phone'] ?? '']) => Http::response(['data' => ['id' => 44, 'phone' => $query['phone'], 'name' => $iw['book'][$query['phone']]]]),
            $path === '/api/v1/me' => Http::response(['data' => ['workspace' => ['name' => 'Casa'], 'credits' => ['balance' => 10], 'token' => ['abilities' => $iw['abilities']]]]),
            $path === '/api/v1/whatsapp/accounts' => Http::response(['data' => [['id' => 7, 'phone' => '+573105550000', 'label' => 'Ventas', 'status' => 'connected', 'is_enabled' => true]]]),
            $path === '/api/v1/webhooks' && $r->method() === 'GET' => Http::response(['data' => []]),
            $path === '/api/v1/webhooks' => Http::response(['data' => ['id' => 31, 'secret' => 'sec-nuevo']], 201),
            str_starts_with($path, '/api/v1/webhooks/31') => Http::response(['data' => ['id' => 31]]),
            default => Http::response(['error' => ['code' => 'not_found', 'message' => 'No existe']], 404),
        };
    }]);
});

function icLookups(): int
{
    return count(Http::recorded(fn (HttpRequest $r) => parse_url($r->url(), PHP_URL_PATH) === '/api/v1/contacts/lookup'));
}

function icAccount($test, array $config = []): ChannelAccount
{
    return ($test->in)(fn () => ChannelAccount::query()->create([
        'workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Ventas', 'status' => 'active',
        'external_id' => '7', 'identity' => '+573105550000', 'config' => ['api_key' => 'iw-clave-de-prueba', 'wa_account_id' => '7', 'webhook_id' => '31', 'webhook_secret' => 'sec-iw'] + $config,
    ]));
}

function icInbound($test, ChannelAccount $account, string $from, ?string $sender, int $id): void
{
    $body = json_encode(['id' => (string) Str::uuid(), 'sent_at' => now()->toIso8601String(), 'event' => 'wa.message.received', 'payload' => [
        'id' => $id, 'channel' => 'wa', 'direction' => 'in', 'from' => $from, 'to' => '+573105550000', 'sender' => $sender, 'contact_id' => 44,
        'body' => 'Hola', 'type' => 'text', 'status' => 'received', 'attachments' => [], 'created_at' => now()->toIso8601String()]]);
    $test->call('POST', '/webhooks/imagina-whats/'.$account->publicId(), [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => ImaginaWhatsSignature::sign((string) $body, (string) $account->credential('webhook_secret')),
    ], (string) $body)->assertOk();
}

function icContact($test, string $e164): ?Contact
{
    return ($test->in)(fn () => PhoneContact::find($test->ws, $e164)?->refresh());
}

/** Una persona que escribió a ese número, con el nombre dado (o sin nombre). */
function icWrote($test, ChannelAccount $account, string $e164, ?string $first = null, ?string $source = null): Contact
{
    return ($test->in)(function () use ($test, $account, $e164, $first, $source) {
        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'phone' => $e164, 'phone_bidx' => BlindIndex::phone($test->ws->id, $e164),
            'first_name' => $first, 'country' => 'CO', 'lifecycle_stage' => 'lead']);
        $contact->forceFill(['name_source' => $source])->save();
        Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
            'status' => 'open', 'last_inbound_at' => now()->subMinutes(random_int(1, 5000))]);

        return $contact;
    });
}

it('el nombre de tus contactos gana al del perfil, se actualiza y un nombre de verdad lo reemplaza', function () {
    $account = icAccount($this);
    $this->iw['book'] = ['+573114445566' => 'Mamá ❤️'];

    icInbound($this, $account, '+573114445566', 'Caro Díaz', 9101);
    $contact = icContact($this, '+573114445566');
    expect($contact->displayName())->toBe('Mamá ❤️')
        ->and($contact->name_source)->toBe(ContactName::WHATSAPP_CONTACTS)
        ->and(ContactName::rank($contact))->toBe(2)
        ->and(ContactName::provisional($contact))->toBeTrue()
        ->and(icLookups())->toBe(1)
        ->and(ImaginaWhatsContactNames::state($account->refresh()))->toBe('ok');

    // El del perfil ya no lo pisa, y la misma persona no se vuelve a buscar en 7 días.
    icInbound($this, $account, '+573114445566', 'Caro D.', 9102);
    expect(icContact($this, '+573114445566')->displayName())->toBe('Mamá ❤️')->and(icLookups())->toBe(1);

    // Pasada la semana, si el negocio le cambió el nombre en sus contactos, se actualiza.
    $this->travel(8)->days();
    $this->iw['book'] = ['+573114445566' => 'Mamá Carolina'];
    icInbound($this, $account, '+573114445566', 'Caro D.', 9103);
    expect(icContact($this, '+573114445566')->displayName())->toBe('Mamá Carolina')->and(icLookups())->toBe(2);

    // Un nombre de verdad (la tienda) lo reemplaza y ya no se busca más.
    ($this->in)(fn () => app(IdentityResolver::class)->resolve($this->ws, null, new IdentityInput(phone: '+573114445566', firstName: 'Carolina', lastName: 'Díaz'), now()));
    $contact = icContact($this, '+573114445566');
    expect($contact->displayName())->toBe('Carolina Díaz')->and($contact->name_source)->toBeNull();
    $this->travel(8)->days();
    icInbound($this, $account, '+573114445566', 'Caro D.', 9104);
    expect(icContact($this, '+573114445566')->displayName())->toBe('Carolina Díaz')->and(icLookups())->toBe(2);

    // Fusión: el de los contactos del otro gana sobre el del perfil del que queda.
    $winner = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'country' => 'CO']));
    $loser = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'country' => 'CO']));
    ($this->in)(function () use ($winner, $loser) {
        ContactName::fromWhatsApp($winner, 'Pipe');
        ContactName::fromContactBook($loser, 'Felipe del gimnasio');
        // El perfil no baja el nombre de los contactos.
        expect(ContactName::fromWhatsApp($loser, 'Pipe'))->toBeFalse();
        app(MergeContacts::class)->handle($winner, $loser, 'manual');
    });
    expect($winner->refresh()->displayName())->toBe('Felipe del gimnasio')->and($winner->name_source)->toBe(ContactName::WHATSAPP_CONTACTS);
});

it('quien no está en tus contactos queda con el del perfil', function () {
    $account = icAccount($this);
    icInbound($this, $account, '+573118889900', 'Jhon', 9201);
    $contact = icContact($this, '+573118889900');
    expect($contact->first_name)->toBe('Jhon')->and($contact->name_source)->toBe(ContactName::WHATSAPP_PROFILE)->and(icLookups())->toBe(1)
        ->and(ImaginaWhatsContactNames::state($account->refresh()))->toBe('ok');
});

it('sin el permiso contacts.view se conecta igual, lo dice y no insiste; con el permiso busca enseguida', function () {
    $this->iw['abilities'] = ['account.view', 'wa.send', 'wa.read', 'wa.accounts.view', 'webhooks.view', 'webhooks.manage'];
    $this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk()
        ->assertJsonPath('meta.imagina_whats.optional_abilities', ['contacts.view', 'wa.accounts.manage']); // 0.77.0: volver a vincular desde aquí
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats/check", ['api_key' => 'iw-clave-de-prueba'])->assertOk()
        ->assertJsonPath('data.missing', [])->assertJsonPath('data.optional_missing', ['contacts.view', 'wa.accounts.manage']);
    $body = ['api_key' => 'iw-clave-de-prueba', 'wa_account_id' => 7, 'accept_risk' => true];
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats", $body)->assertCreated()
        ->assertJsonPath('data.contact_names', 'permission');
    $account = ($this->in)(fn () => ChannelAccount::query()->where('provider', 'imagina_whats')->sole());

    // Nadie se busca mientras no pasen 24 horas.
    icInbound($this, $account, '+573114445566', null, 9301);
    $this->artisan('igr:imagina-whats:names', ['--pending' => true])->assertSuccessful();
    expect(icLookups())->toBe(0);

    // Al día siguiente lo intenta una vez; Imagina Whats dice que falta el permiso y vuelve a esperar.
    $this->travel(25)->hours();
    $this->iw['lookup_error'] = Http::response(['error' => ['code' => 'missing_ability', 'message' => 'Falta', 'details' => ['ability' => 'contacts.view']]], 403);
    $this->artisan('igr:imagina-whats:names', ['--pending' => true])->assertSuccessful();
    $this->artisan('igr:imagina-whats:names', ['--pending' => true])->assertSuccessful();
    expect(icLookups())->toBe(1)->and(ImaginaWhatsContactNames::state($account->refresh()))->toBe('permission');

    // Conectar con una clave que sí lo tiene: los nombres de quienes ya escribieron se buscan enseguida.
    $this->iw['lookup_error'] = null;
    $this->iw['abilities'][] = 'contacts.view';
    $this->iw['book'] = ['+573114445566' => 'Tía Rosa'];
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats", $body)->assertCreated();
    expect($res->json('data.contact_names'))->toBe('ok')
        ->and(icContact($this, '+573114445566')->displayName())->toBe('Tía Rosa')
        ->and(ImaginaWhatsContactNames::state($account->refresh()))->toBe('ok');

    // Un plan de Imagina Whats sin contactos se dice distinto.
    ImaginaWhatsContactNames::markDenied($account, 'plan');
    $rows = collect($this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk()->json('data'));
    expect($rows->firstWhere('provider', 'imagina_whats')['contact_names'])->toBe('plan')
        ->and($rows->firstWhere('provider', 'meta_cloud')['contact_names'])->toBeNull();
});

it('cada hora busca a quienes escribieron sin nombre: de a 30 con pausa, sin repetir y sin tocar nombres de verdad', function () {
    $account = icAccount($this);
    $book = [];
    for ($i = 0; $i < 34; $i++) {
        $phone = '+5731200'.str_pad((string) $i, 5, '0', STR_PAD_LEFT);
        icWrote($this, $account, $phone);
        $book[$phone] = 'Amigo '.$i;
    }
    $profile = icWrote($this, $account, '+573129990001', 'Lucho', ContactName::WHATSAPP_PROFILE);
    $real = icWrote($this, $account, '+573129990002', 'Andrea');
    // Escribió por otro número (el oficial): no es de esta cuenta.
    $other = icWrote($this, $this->wa, '+573129990003');
    $book += ['+573129990001' => 'Luis Primo', '+573129990002' => 'Andre', '+573129990003' => 'Otro'];
    $this->iw['book'] = $book;

    $this->artisan('igr:imagina-whats:names', ['--pending' => true])->assertSuccessful();
    expect(icLookups())->toBe(FillImaginaWhatsContactNames::MAX_LOOKUPS);
    Sleep::assertSleptTimes(FillImaginaWhatsContactNames::MAX_LOOKUPS - 1);

    $this->artisan('igr:imagina-whats:names', ['--pending' => true])->assertSuccessful();
    expect(icLookups())->toBe(35);
    $this->artisan('igr:imagina-whats:names', ['--pending' => true])->assertSuccessful();
    expect(icLookups())->toBe(35);

    $filled = ($this->in)(fn () => Contact::query()->where('name_source', ContactName::WHATSAPP_CONTACTS)->count());
    expect($filled)->toBe(35)
        ->and($profile->refresh()->displayName())->toBe('Luis Primo')
        ->and($real->refresh()->displayName())->toBe('Andrea')
        ->and($other->refresh()->first_name)->toBeNull();

    // Con un límite de Imagina Whats se corta y la persona queda para la próxima vuelta.
    $late = icWrote($this, $account, '+573129990004');
    $this->iw['book']['+573129990004'] = 'Vecina';
    $this->iw['lookup_error'] = Http::response(['error' => ['code' => 'rate_limited', 'message' => 'Espera']], 429);
    $this->artisan('igr:imagina-whats:names', ['--pending' => true])->assertSuccessful();
    expect($late->refresh()->first_name)->toBeNull();
    $this->iw['lookup_error'] = null;
    $this->artisan('igr:imagina-whats:names', ['--pending' => true])->assertSuccessful();
    expect($late->refresh()->displayName())->toBe('Vecina')->and(icLookups())->toBe(37);
});
