<?php

declare(strict_types=1);

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\ReceiveEmail;
use App\Domain\Messaging\Email\Reception\Reception;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Messaging\Support\DnsResolver;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Messaging\Support\MailboxFixtures;

/*
 * Conectar una dirección (0.96.0, docs/diseno/correo-que-entra.md §2): el dueño escribe la suya, la app dice dónde está, le da a dónde
 * reenviar y sabe cuándo llegó el primero.
 */

uses(MailboxFixtures::class);

beforeEach(function () {
    $this->travelTo('2026-12-17 15:00:00'); // jueves, 10:00 en Bogotá
    $this->setUpMailbox();
    config(['igr-messaging.inbound_mail.via' => 'door']);
    config(['igr-messaging.inbound_mail.ready_for' => Reception::mark()]);
    $this->mailboxes = "{$this->api}/mailboxes";
    $this->connects = fn (array $data = []) => $this->actingAs($this->owner)->postJson($this->mailboxes, $data + ['public_address' => 'soporte@tienda.co', 'name' => 'Soporte']);
});

/** El DNS: a dónde llega el correo de cada dominio (null = no se pudo mirar). */
function mailHostsAre(array $mx): void
{
    app()->instance(DnsResolver::class, new class($mx) extends DnsResolver
    {
        /** @param array<string, list<string>|null> $mx */
        public function __construct(private readonly array $mx) {}

        public function mx(string $name): ?array
        {
            return array_key_exists($name, $this->mx) ? $this->mx[$name] : [];
        }

        public function txt(string $name): array
        {
            return [];
        }
    });
}

it('dice dónde está el correo, para mostrar solo sus pasos', function (string $email, ?array $mx, ?string $provider, ?bool $receives) {
    mailHostsAre(['negocio.co' => $mx]);

    $this->actingAs($this->owner)->postJson("{$this->mailboxes}/check", ['email' => $email])->assertOk()
        ->assertExactJson(['email' => strtolower($email), 'provider' => $provider, 'receives' => $receives]);
})->with([
    'Gmail' => ['Ventas.Negocio@gmail.com', null, 'gmail', true],
    'Outlook personal' => ['negocio@hotmail.com', null, 'outlook', true],
    'Google Workspace' => ['ventas@negocio.co', ['aspmx.l.google.com', 'alt1.aspmx.l.google.com'], 'workspace', true],
    'Google Workspace, de los nuevos' => ['ventas@negocio.co', ['smtp.google.com'], 'workspace', true],
    'Microsoft 365' => ['ventas@negocio.co', ['negocio-co.mail.protection.outlook.com'], 'm365', true],
    'Microsoft 365, de los nuevos' => ['ventas@negocio.co', ['negocio-co.a-v1.mx.microsoft'], 'm365', true],
    'el del hosting' => ['ventas@negocio.co', ['mail.negocio.co'], 'other', true],
    'uno que se hace pasar por Google' => ['ventas@negocio.co', ['mx.google.com.negocio.co'], 'other', true],
    'un dominio que no recibe' => ['ventas@negocio.co', [], null, false],
    'no se pudo mirar' => ['ventas@negocio.co', null, null, null],
]);

it('conecta una dirección: a dónde reenviar, con qué nombre y en qué buzón está', function () {
    mailHostsAre(['tienda.co' => ['aspmx.l.google.com']]);
    $box = ($this->connects)()->assertCreated()->json('data');

    expect($box)->toMatchArray(['name' => 'Soporte', 'public_address' => 'soporte@tienda.co', 'provider' => 'workspace', 'status' => 'active', 'bank_notices' => false, 'to' => null,
        'confirmation' => null, 'problem' => null, 'verified_at' => null, 'last_received_at' => null, 'week' => ['received' => 0, 'chats' => 0]])
        ->and($box['address'])->toMatch('/^pinturas-la-14-[a-z0-9]{4}@correo\.growth\.test$/')->and($box['account_id'])->toStartWith('cha_');
    $this->actingAs($this->owner)->getJson($this->mailboxes)->assertOk()->assertJsonPath('ready', true)->assertJsonPath('via', 'door')->assertJsonPath('max', 10)->assertJsonPath('data.*.name', ['Ventas', 'Soporte']);
    $this->assertDatabaseHas('audit_logs', ['workspace_id' => $this->ws->id, 'action' => 'channel.mailbox_created']);
    // Recibe: no aparece entre las que envían, y el correo del negocio sigue siendo el de siempre.
    expect($this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk()->json('data.*.provider'))->not->toContain('mailbox');
});

it('no la conecta con un correo que no sirve, y dice por qué', function (string $address, string $why) {
    ($this->connects)(['public_address' => $address])->assertUnprocessable()->assertJsonValidationErrors(['public_address' => $why]);
    expect(InboundMailbox::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->count())->toBe(1);
})->with([
    'la que ya está' => ['Ventas@tienda.co', 'Ya recibes lo de ventas@tienda.co en «Ventas».'],
    'la de la plataforma' => ['tu-negocio-7k2m@correo.growth.test', 'la que conocen tus clientes'],
    'algo que no es un correo' => ['ventas.tienda.co', 'correo'],
]);

it('hasta diez por negocio', function () {
    ($this->in)(function () {
        foreach (range(2, 10) as $n) {
            Mailboxes::create($this->ws, "Área {$n}", "area{$n}@tienda.co");
        }
    });
    ($this->connects)()->assertUnprocessable()->assertJsonValidationErrors(['public_address' => 'hasta 10 direcciones']);
});

it('la conecta quien conecta los demás canales; los demás la ven, sin el código de Gmail', function () {
    ($this->in)(fn () => $this->box->forceFill(['confirmation' => ['url' => 'https://mail-settings.google.com/mail/vf-1', 'code' => '123456789', 'from' => 'ventas@tienda.co'], 'confirmation_at' => now()])->save());
    foreach ([WorkspaceRole::Marketing, WorkspaceRole::Agent, WorkspaceRole::Viewer] as $role) {
        $member = $this->addMember($this->ws, $role);
        $this->actingAs($member)->getJson($this->mailboxes)->assertOk()->assertJsonPath('data.0.confirmation', null)->assertJsonPath('data.0.name', 'Ventas');
        $this->actingAs($member)->postJson($this->mailboxes, ['public_address' => 'soporte@tienda.co', 'name' => 'Soporte'])->assertForbidden();
        $this->actingAs($member)->patchJson("{$this->mailboxes}/{$this->box->publicId()}", ['name' => 'Otro'])->assertForbidden();
        $this->actingAs($member)->getJson("{$this->mailboxes}/{$this->box->publicId()}/live")->assertForbidden();
        $this->actingAs($member)->postJson("{$this->mailboxes}/{$this->box->publicId()}/confirmed")->assertForbidden();
    }
    $this->actingAs($this->owner)->getJson($this->mailboxes)->assertJsonPath('data.0.confirmation.code', '123456789');
});

it('sin la recepción lista no se ofrece, y con un plan sin Conversaciones tampoco', function () {
    config(['igr-messaging.inbound_mail.ready_for' => null]);
    $this->actingAs($this->owner)->getJson($this->mailboxes)->assertOk()->assertJsonPath('ready', false);
    ($this->connects)()->assertUnprocessable()->assertJsonValidationErrors(['public_address' => 'Plataforma → Ajustes → Correo que entra']);

    config(['igr-messaging.inbound_mail.ready_for' => Reception::mark()]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function allows(Workspace $workspace, string $module): bool
        {
            return $module !== 'inbox';
        }

        public function limit(Workspace $workspace, string $key): ?int
        {
            return null;
        }

        public function planFor(Workspace $workspace): ?string
        {
            return 'solo-campanas';
        }
    });
    ($this->connects)()->assertStatus(402)->assertJsonPath('error', 'plan_required');
});

it('a quién le llega es una regla del reparto, de primera; los chats que entran ya van a esa persona o equipo', function () {
    $ana = $this->addMember($this->ws, WorkspaceRole::Agent);
    $team = ($this->in)(function () use ($ana) {
        $settings = (array) $this->ws->settings;
        $settings['inbox'] = ['auto_assign' => true, 'rules' => [['when' => ['channel' => 'email'], 'to' => ['user' => $this->owner->publicId()]]]];
        $this->ws->forceFill(['settings' => $settings])->save();

        return InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'method' => 'round_robin', 'member_ids' => [$ana->id]]);
    });
    $url = "{$this->mailboxes}/{$this->box->publicId()}";
    $this->actingAs($this->owner)->patchJson($url, ['to' => ['user' => $ana->publicId()]])->assertOk()->assertJsonPath('data.to', ['user' => $ana->publicId(), 'name' => $ana->name]);
    expect($this->ws->refresh()->setting('inbox.rules'))->toBe([
        ['when' => ['account' => $this->mailbox->publicId()], 'to' => ['user' => $ana->publicId()]],
        ['when' => ['channel' => 'email'], 'to' => ['user' => $this->owner->publicId()]],
    ]);
    $this->arrives($this->mail('¿Cuánto cuesta?'));
    expect($this->mailChats()->sole()->assignee_id)->toBe($ana->id);

    // Cambia: es la misma regla. Y «según las reglas de la bandeja» la quita.
    $this->actingAs($this->owner)->patchJson($url, ['to' => ['team' => $team->publicId()]])->assertOk()->assertJsonPath('data.to', ['team' => $team->publicId(), 'name' => 'Ventas']);
    expect($this->ws->refresh()->setting('inbox.rules'))->toHaveCount(2);
    $this->actingAs($this->owner)->patchJson($url, ['to' => null])->assertOk()->assertJsonPath('data.to', null);
    expect($this->ws->refresh()->setting('inbox.rules'))->toHaveCount(1);
    $this->actingAs($this->owner)->patchJson($url, ['to' => ['user' => $this->addMember($this->ws, WorkspaceRole::Viewer)->publicId()]])->assertUnprocessable()
        ->assertJsonValidationErrors(['to' => 'no atiende la bandeja']);
});

it('cambia el nombre, la dirección de donde viene y el buzón, sin cambiar a dónde se reenvía', function () {
    $before = Mailboxes::address($this->box);
    $this->actingAs($this->owner)->patchJson("{$this->mailboxes}/{$this->box->publicId()}", ['name' => 'Pedidos', 'public_address' => 'Pedidos@tienda.co', 'provider' => 'm365', 'bank_notices' => true])
        ->assertOk()->assertJsonPath('data.name', 'Pedidos')->assertJsonPath('data.public_address', 'pedidos@tienda.co')->assertJsonPath('data.provider', 'm365')
        ->assertJsonPath('data.bank_notices', true)->assertJsonPath('data.address', $before);
    $this->assertDatabaseHas('audit_logs', ['workspace_id' => $this->ws->id, 'action' => 'channel.mailbox_updated']);
    // La cuenta de la bandeja es la misma, con su nombre nuevo.
    expect($this->mailbox->refresh())->display_name->toBe('Pedidos')->identity->toBe('pedidos@tienda.co');
});

it('quitarla deja sus chats y descarta lo que siga llegando, sin guardar nada; volver a conectarla recupera la misma dirección', function () {
    $address = Mailboxes::address($this->box);
    $this->arrives($this->mail('¿Cuánto cuesta?'));
    $this->actingAs($this->owner)->deleteJson("{$this->api}/channels/{$this->mailbox->publicId()}")->assertOk();

    expect(app(ReceiveEmail::class)->accept($this->mail('Sigo esperando'), [$address]))->toBe([])
        ->and(InboundEmail::withoutWorkspaceScope()->count())->toBe(1)->and(Storage::disk('local')->allFiles('mail'))->toBe([])
        ->and($this->mailChats())->toHaveCount(1);
    $this->actingAs($this->owner)->getJson($this->mailboxes)->assertJsonPath('data', []);

    // Otra dirección nunca es la de antes; la misma, sí.
    expect(($this->connects)()->assertCreated()->json('data.address'))->not->toBe($address);
    ($this->connects)(['public_address' => 'VENTAS@tienda.co', 'name' => 'Ventas otra vez'])->assertOk()->assertJsonPath('data.address', $address)
        ->assertJsonPath('data.name', 'Ventas otra vez')->assertJsonPath('reconnected', true);
    $this->arrives($this->mail('Sigo esperando', also: $this->replies('m1@cliente.example')));
    expect($this->mailChats())->toHaveCount(1)->and($this->mailMessages($this->mailChats()->sole()->id))->toHaveCount(2)
        ->and(ChannelAccount::withoutWorkspaceScope()->where('provider', 'mailbox')->count())->toBe(2);
});

it('una dirección no se maneja como un canal que envía', function () {
    $url = "{$this->api}/channels/{$this->mailbox->publicId()}";
    $this->actingAs($this->owner)->patchJson($url, ['is_default' => true])->assertNotFound();
    $this->actingAs($this->owner)->postJson("{$url}/test", ['to' => 'a@b.co'])->assertNotFound();
    $this->actingAs($this->owner)->getJson("{$url}/dns")->assertNotFound();
    expect($this->mailbox->refresh()->is_default)->toBeFalse();
});

it('«Mándate un correo»: la pantalla abierta espera y muestra el que llega', function () {
    $live = fn (?string $since = null) => $this->actingAs($this->owner)->getJson("{$this->mailboxes}/{$this->box->publicId()}/live".($since !== null ? '?since='.urlencode($since) : ''))->assertOk()->json();
    $this->arrives($this->mail('Uno de antes'));
    $this->travel(5)->minutes();
    $opened = $live()['now'];
    expect($live($opened)['last'])->toBeNull();

    $this->travel(20)->seconds();
    $this->arrives($this->mail('¿Funciona?', subject: 'Prueba'));
    $last = $live($opened)['last'];
    expect($last)->toMatchArray(['state' => 'chat', 'reason' => null, 'from' => ['name' => 'Luisa Gómez', 'email' => 'luisa@cliente.example'], 'subject' => 'Prueba', 'direct' => false])
        ->and($last['conversation_id'])->toBe($this->mailChats()->last()->publicId());
});

it('uno que se mandó a la dirección de la app no prueba el reenvío, y el del propio negocio dice por qué no es un chat', function () {
    $live = fn () => $this->actingAs($this->owner)->getJson("{$this->mailboxes}/{$this->box->publicId()}/live?since=".urlencode(now()->subMinute()->toIso8601String()))->assertOk()->json('last');
    $this->arrives($this->mail('Prueba', also: fn ($m) => $m->to(Mailboxes::address($this->box))));
    expect($live())->toMatchArray(['state' => 'chat', 'direct' => true]);

    $this->travel(10)->seconds();
    $this->arrives($this->mail('Prueba', from: 'Marcela <marcela@tienda.co>'));
    expect($live())->toMatchArray(['state' => 'other', 'reason' => 'own', 'direct' => false, 'conversation_id' => null]);
});

it('«Cómo va»: cuándo llegó el último, cuántos esta semana y cuántos fueron un chat', function () {
    $this->arrives($this->mail('Uno viejo'));
    $this->travel(8)->days();
    $this->arrives($this->mail('¿Cuánto cuesta?', subject: 'Otro tema'));
    $this->arrives($this->mail('Quiero uno', subject: 'Y otro'));
    $this->arrives(self::sample('boletin'));

    $box = $this->actingAs($this->owner)->getJson($this->mailboxes)->assertOk()->json('data.0');
    expect($box['week'])->toBe(['received' => 3, 'chats' => 2])->and($box['last_received_at'])->toBe(now()->toIso8601String());
});

it('mostrar las direcciones cuesta lo mismo con una que con varias', function () {
    $count = function (): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($this->owner)->getJson($this->mailboxes)->assertOk();

        return count(DB::getQueryLog());
    };
    $one = $count();
    ($this->in)(function () {
        foreach (range(2, 6) as $n) {
            Mailboxes::create($this->ws, "Área {$n}", "area{$n}@tienda.co");
        }
    });
    expect($count())->toBeLessThanOrEqual($one);
});

it('los chats de una dirección quitada se siguen abriendo', function () {
    $this->arrives($this->mail('¿Cuánto cuesta?'));
    $this->actingAs($this->owner)->deleteJson("{$this->api}/channels/{$this->mailbox->publicId()}")->assertOk();
    $chat = Conversation::withoutWorkspaceScope()->sole();
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$chat->publicId()}")->assertOk()->assertJsonPath('id', $chat->publicId());
});
