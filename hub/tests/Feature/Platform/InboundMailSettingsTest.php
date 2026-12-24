<?php

use App\Domain\Billing\Platform\InstallationDoctor;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Reception\MailDoor;
use App\Domain\Messaging\Email\Reception\ReceivingSetup;
use App\Domain\Messaging\Email\Reception\Reception;
use App\Domain\Platform\Settings\PlatformSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Messaging\Support\MailboxFixtures;
use Tests\Feature\Messaging\Support\ReceptionFixtures;

/*
 * 0.96.0 (docs/diseno/correo-que-entra.md §6): Plataforma → Ajustes → Correo que entra. Quien administra deja lista la recepción sin abrir la
 * consola de Amazon, y la revisión de la instalación dice cómo está sin alarmar a quien nunca la quiso.
 */

uses(MailboxFixtures::class, ReceptionFixtures::class);

beforeEach(function () {
    $this->setUpMailbox();
    $this->setUpAmazon();
    config(['app.url' => 'https://growth.imagina.cloud', 'igr-messaging.inbound_mail.domain' => null, 'igr-messaging.inbound_mail.ready_for' => null]);
    $this->admin = $this->userWith2fa(['is_platform_admin' => true]);
    $this->section = fn (?array $json = null): array => collect(($json ?? $this->actingAs($this->admin)->getJson('/api/platform/settings')->assertOk()->json())['sections'])->firstWhere('key', 'inbound');
    $this->save = fn (array $values, array $more = []) => $this->actingAs($this->admin)->putJson('/api/platform/settings/inbound', ['values' => $values] + $more);
    $this->check = fn (): array => collect(app(InstallationDoctor::class)->run())->firstWhere('key', 'email.inbound')->toArray();
    $this->mxHosts = [];
});

it('propone el subdominio y trae la política, sin mostrar lo que la app anota sola', function () {
    $section = ($this->section)();
    expect($section['info'])->toMatchArray(['configured' => false, 'via' => 'amazon', 'region' => 'us-east-1', 'suggested_domain' => 'entra.imagina.cloud', 'setup' => null, 'addresses' => 1])
        ->and($section['info']['door'])->toBe(['configured' => false, 'last_at' => null, 'refused' => null])
        ->and(array_column($section['fields'], 'key'))->toBe(['via', 'domain', 'region', 'alias'])
        ->and($section['info']['guide']['webhook_url'])->toBe('https://growth.imagina.cloud/webhooks/ses/inbound')
        ->and($section['info']['guide']['worker'])->toContain('X-IGR-Signature');
    $policy = json_decode($section['info']['guide']['iam_policy'], true);
    // Todo lo que usa «Preparar ahora», y nada de la cuenta que no sea nuestro.
    expect(collect($policy['Statement'])->flatMap(fn (array $s) => $s['Action'])->sort()->values()->all())->toBe(collect(ReceivingSetup::PERMISSIONS)->flatten()->sort()->values()->all())
        ->and(collect($policy['Statement'])->firstWhere('Sid', 'IgrGuardarLosCorreos')['Resource'])->toBe(['arn:aws:s3:::igr-mail-*', 'arn:aws:s3:::igr-mail-*/*'])
        ->and(collect($policy['Statement'])->firstWhere('Sid', 'IgrAvisosDeLosCorreos')['Resource'])->toBe('arn:aws:sns:*:*:igr-mail-*');
});

it('no deja guardar un dominio que ya recibe correo, el del panel ni uno mal escrito', function () {
    $this->mxHosts = ['aspmx.l.google.com'];
    ($this->save)(['domain' => 'imagina.cloud'])->assertUnprocessable()->assertJsonPath('errors', fn (array $e) => str_contains($e['values.domain'][0], 'aspmx.l.google.com') && str_contains($e['values.domain'][0], 'entra.imagina.cloud'));
    $this->mxHosts = [];
    ($this->save)(['domain' => 'growth.imagina.cloud'])->assertUnprocessable()->assertJsonPath('errors', fn (array $e) => str_contains($e['values.domain'][0], 'es la dirección del panel'));
    ($this->save)(['domain' => 'https://entra.imagina.cloud/'])->assertUnprocessable()->assertJsonValidationErrors('values.domain');
    ($this->save)(['region' => 'ca-west-1'])->assertUnprocessable()->assertJsonValidationErrors('values.region');
    // Lo que anota la app no se puede mandar desde la pantalla.
    foreach (['topic_arn', 'bucket', 'ready_for', 'door_key', 'door_secret'] as $internal) {
        ($this->save)([$internal => 'x'])->assertUnprocessable();
    }
    expect(Mailboxes::domain())->toBeNull();

    ($this->save)(['domain' => 'Entra.Imagina.cloud'])->assertOk();
    expect(Mailboxes::domain())->toBe('entra.imagina.cloud');
    // Con el MX ya puesto hacia Amazon se puede volver a guardar.
    $this->mxHosts = ['inbound-smtp.us-east-1.amazonaws.com'];
    ($this->save)(['region' => 'us-east-1'])->assertOk();
    // Por Cloudflare el MX es de Cloudflare: es lo que tiene que ser.
    $this->mxHosts = ['route1.mx.cloudflare.net'];
    ($this->save)(['via' => 'door', 'domain' => 'correo.imagina.cloud', 'alias' => 'entra'], ['confirm' => true])->assertOk();
    expect(Mailboxes::address($this->box))->toBe('entra+'.$this->box->local_part.'@correo.imagina.cloud');
    ($this->save)(['alias' => 'en tra'])->assertUnprocessable()->assertJsonValidationErrors('values.alias');
});

it('cambiar el dominio cuando ya hay negocios recibiendo pide confirmarlo', function () {
    ($this->save)(['domain' => 'entra.imagina.cloud'])->assertOk(); // antes no había ninguno
    ($this->save)(['domain' => 'otro.imagina.cloud'])->assertUnprocessable()->assertJson(['needs_confirm' => true])->assertJsonPath('message', fn (string $m) => str_contains($m, '1 dirección') && str_contains($m, 'entra.imagina.cloud'));
    ($this->save)(['via' => 'door', 'alias' => 'entra'])->assertUnprocessable()->assertJson(['needs_confirm' => true]); // la dirección también cambia
    ($this->save)(['via' => 'door'])->assertOk(); // con la misma dirección, no hay nada que avisar
    ($this->save)(['via' => null, 'domain' => 'otro.imagina.cloud'], ['confirm' => true])->assertOk();
    expect(Mailboxes::domain())->toBe('otro.imagina.cloud');
    // Sin direcciones conectadas, tampoco.
    $this->mailbox->forceFill(['status' => 'disconnected', 'removed_at' => now()])->save();
    ($this->save)(['domain' => 'entra.imagina.cloud'])->assertOk();
});

it('«Preparar ahora» deja todo listo, lo cuenta por pasos y queda en la auditoría', function () {
    ($this->save)(['domain' => 'entra.imagina.cloud'])->assertOk();
    [$this->aws['identities'], $this->aws['verified']] = [['imagina.cloud'], ['imagina.cloud']];
    $res = $this->actingAs($this->admin)->postJson('/api/platform/settings/inbound/setup')->assertOk();
    expect($res->json('result.status'))->toBe('incomplete')
        ->and(($this->section)($res->json())['info']['setup']['steps'][8])->toMatchArray(['key' => 'mx', 'status' => 'missing', 'records' => [['type' => 'MX', 'name' => 'entra.imagina.cloud', 'value' => '10 inbound-smtp.us-east-1.amazonaws.com']]]);
    $this->mxHosts = ['inbound-smtp.us-east-1.amazonaws.com'];
    $res = $this->actingAs($this->admin)->postJson('/api/platform/settings/inbound/setup')->assertOk();
    expect($res->json('result.status'))->toBe('ready')->and(($this->section)($res->json())['info']['configured'])->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', 'platform.inbound_setup')->count())->toBe(2);
    // Otro dominio hay que prepararlo otra vez.
    $this->mxHosts = [];
    ($this->save)(['domain' => 'otro.imagina.cloud'], ['confirm' => true])->assertOk();
    expect(($this->section)()['info'])->toMatchArray(['configured' => false, 'setup' => null]);
});

it('la dirección y el secreto de la otra puerta se ven una vez', function () {
    ($this->save)(['via' => 'door', 'domain' => 'correo.imagina.cloud'])->assertOk();
    $res = $this->actingAs($this->admin)->postJson('/api/platform/settings/inbound/door')->assertOk();
    expect($res->json('door.url'))->toStartWith('https://growth.imagina.cloud/webhooks/mail/')->and($res->json('door.secret'))->toMatch('/^[a-f0-9]{64}$/');
    $again = $this->actingAs($this->admin)->getJson('/api/platform/settings')->assertOk();
    expect($again->getContent())->not->toContain($res->json('door.secret'))->not->toContain(basename($res->json('door.url')))
        ->and(($this->section)($again->json())['info']['door'])->toMatchArray(['configured' => true]);
    $audit = DB::table('audit_logs')->where('action', 'platform.inbound_door_created')->sole();
    expect(json_encode($audit))->not->toContain($res->json('door.secret'))->not->toContain(basename($res->json('door.url')));
});

it('solo quien administra la plataforma', function () {
    foreach (['setup', 'door'] as $path) {
        $this->actingAs($this->owner)->postJson("/api/platform/settings/inbound/{$path}")->assertForbidden();
    }
});

it('la revisión de la instalación informa, avisa a medias y solo alarma si había negocios recibiendo', function () {
    expect(($this->check)())->toMatchArray(['status' => 'info', 'link' => 'pestana=ajustes&seccion=inbound']);
    app(PlatformSettings::class)->save(['inbound.domain' => 'entra.growth.test']);
    config(['igr-messaging.inbound_mail.domain' => 'entra.growth.test']);
    expect(($this->check)()['status'])->toBe('warning'); // con el dominio y sin preparar

    app(ReceivingSetup::class)->ensure(); // falta el MX
    expect(($this->check)())->toMatchArray(['status' => 'warning'])->and(($this->check)()['items'])->toHaveCount(1)->and(($this->check)()['items'][0])->toContain('MX');
    $this->mxHosts = ['inbound-smtp.us-east-1.amazonaws.com'];
    app(ReceivingSetup::class)->ensure();
    expect(($this->check)()['status'])->toBe('ok');

    // Desapareció el MX. Sin nadie recibiendo es un aviso; con un negocio, un error.
    $this->mxHosts = [];
    app(ReceivingSetup::class)->ensure();
    expect(Mailboxes::ready())->toBeTrue()->and(($this->check)())->toMatchArray(['status' => 'error'])->and(($this->check)()['title'])->toContain('dejó de recibir');
    $this->mailbox->forceFill(['status' => 'disconnected', 'removed_at' => now()])->save();
    expect(($this->check)()['status'])->toBe('warning');
});

it('la revisión también mira la otra puerta', function () {
    config(['igr-messaging.inbound_mail.domain' => 'correo.growth.test', 'igr-messaging.inbound_mail.via' => 'door']);
    expect(($this->check)())->toMatchArray(['status' => 'warning'])->and(($this->check)()['detail'])->toContain('Crea la dirección');
    MailDoor::create();
    expect(($this->check)()['detail'])->toContain('Todavía no llega');
    MailDoor::done('una');
    expect(($this->check)()['status'])->toBe('ok')->and(Reception::ready())->toBeTrue();
    MailDoor::refused('signature');
    expect(($this->check)())->toMatchArray(['status' => 'error'])->and(($this->check)()['detail'])->toContain('secreto');
    Cache::flush();
});
