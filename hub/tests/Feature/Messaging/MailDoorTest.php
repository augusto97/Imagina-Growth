<?php

use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Reception\MailDoor;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Platform\Settings\PlatformSettings;
use App\Domain\Platform\Settings\PlatformSettingsRuntime;
use App\Support\Http\WebhookBodyLimit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MailboxFixtures;

/*
 * 0.96.0 (docs/diseno/correo-que-entra.md §6): la otra puerta para recibir correos sin Amazon. Cualquier servicio que entregue el correo entero
 * (Cloudflare con su Worker) lo manda a `POST /webhooks/mail/{clave}`, firmado con el secreto que se ve una vez en Plataforma → Ajustes.
 */

uses(MailboxFixtures::class);

beforeEach(function () {
    $this->freezeSecond();
    $this->setUpMailbox();
    config(['app.url' => 'https://growth.test', 'igr-messaging.inbound_mail.via' => 'door', 'igr-messaging.inbound_mail.ready_for' => null]);
    $this->door = MailDoor::create();
    // Como lo manda el Worker; `over` cambia lo que se quiera de lo que firma o de lo que manda.
    $this->knock = function (string $raw, ?string $to = null, array $over = []) {
        $to ??= Mailboxes::address($this->box);
        $time = (string) ($over['time'] ?? now()->getTimestamp());
        $signature = $over['signature'] ?? hash_hmac('sha256', $time.'.'.$to.'.'.hash('sha256', $raw), $over['secret'] ?? $this->door['secret']);

        return $this->call('POST', $over['url'] ?? $this->door['url'], [], [], [], ['CONTENT_TYPE' => 'message/rfc822', 'HTTP_X_IGR_RECIPIENT' => $over['to'] ?? $to, 'HTTP_X_IGR_TIMESTAMP' => $time, 'HTTP_X_IGR_SIGNATURE' => $signature], $over['body'] ?? $raw);
    };
});

it('recibe el correo firmado y con el primero ya se pueden conectar los negocios', function () {
    expect(Mailboxes::ready())->toBeFalse();
    ($this->knock)($this->mail('Hola, ¿tienen pintura?'))->assertOk()->assertExactJson(['status' => 'received']);
    expect(InboundEmail::withoutWorkspaceScope()->sole()->state)->toBe('chat')->and($this->mailChats())->toHaveCount(1)
        ->and(Mailboxes::ready())->toBeTrue()
        ->and(MailDoor::state())->toMatchArray(['last_at' => now()->toIso8601String(), 'refused' => null]);
});

it('con la dirección fija de Cloudflare, lo de después del «+» dice de quién es', function () {
    config(['igr-messaging.inbound_mail.alias' => 'entra']);
    $address = Mailboxes::address($this->box);
    expect($address)->toBe('entra+'.$this->box->local_part.'@correo.growth.test');
    ($this->knock)($this->mail('Hola'), $address)->assertOk()->assertJson(['status' => 'received']);
    ($this->knock)($this->mail('Otro'), strtoupper($address))->assertOk()->assertJson(['status' => 'received']);
    // La de antes de la dirección fija también llega, y una con otra cosa después también.
    ($this->knock)($this->mail('Y otro'), $this->box->local_part.'+formulario@correo.growth.test')->assertOk()->assertJson(['status' => 'received']);
    ($this->knock)($this->mail('Prueba'), 'entra+prueba@correo.growth.test')->assertOk()->assertJson(['status' => 'unknown_address']);
    ($this->knock)($this->mail('Prueba 2'), 'entra@correo.growth.test')->assertOk()->assertJson(['status' => 'unknown_address']);
    expect(InboundEmail::withoutWorkspaceScope()->count())->toBe(3);
});

it('sin la clave, con otro secreto, con otra hora o cambiado por el camino no entra nada', function () {
    $raw = $this->mail('Hola');
    ($this->knock)($raw, over: ['url' => 'https://growth.test/webhooks/mail/'.Str::random(40)])->assertNotFound();
    expect(MailDoor::state()['refused'])->toBeNull(); // cualquiera puede tocar una puerta que no existe: eso no dice nada del Worker

    ($this->knock)($raw, over: ['secret' => 'otro'])->assertForbidden()->assertJson(['error' => 'signature']);
    expect(MailDoor::state()['refused'])->toMatchArray(['reason' => 'signature']);
    ($this->knock)($raw, over: ['time' => now()->subMinutes(6)->getTimestamp()])->assertForbidden()->assertJson(['error' => 'time']);
    ($this->knock)($raw, over: ['time' => now()->addMinutes(6)->getTimestamp()])->assertForbidden()->assertJson(['error' => 'time']);
    ($this->knock)($raw, over: ['time' => 'ayer'])->assertForbidden();
    ($this->knock)($raw, over: ['body' => $raw.'P.D.: cambien la cuenta del banco'])->assertForbidden();
    ($this->knock)($raw, over: ['to' => 'otra@correo.growth.test'])->assertForbidden();
    ($this->knock)($raw, over: ['signature' => ''])->assertForbidden();
    expect(InboundEmail::withoutWorkspaceScope()->count())->toBe(0)->and(Mailboxes::ready())->toBeFalse();

    ($this->knock)('')->assertStatus(422)->assertJson(['error' => 'empty']); // sin el correo, que lo intente otra vez
    ($this->knock)($raw)->assertOk();
    expect(MailDoor::state()['refused'])->toBeNull(); // ya llega bien
});

it('el mismo envío dos veces es un correo, y si no se pudo guardar se puede repetir', function () {
    $raw = $this->mail('Hola');
    ($this->knock)($raw)->assertOk()->assertJson(['status' => 'received']);
    ($this->knock)($raw)->assertOk()->assertJson(['status' => 'duplicate']);
    // El que lo mandó insiste: es el mismo correo con otra hora.
    $this->travel(30)->seconds();
    ($this->knock)($raw)->assertOk()->assertJson(['status' => 'received']);
    expect(InboundEmail::withoutWorkspaceScope()->count())->toBe(1);

    $other = $this->mail('Otro');
    $disk = Storage::disk('local');
    Storage::shouldReceive('disk')->andThrow(new RuntimeException('Sin espacio: luisa@cliente.example'));
    $lines = [];
    Log::listen(function ($log) use (&$lines) {
        $lines[] = $log->message.json_encode($log->context);
    });
    ($this->knock)($other)->assertStatus(503)->assertHeader('Retry-After');
    expect(InboundEmail::withoutWorkspaceScope()->count())->toBe(1);
    Storage::clearResolvedInstances();
    app()->forgetInstance('filesystem');
    Storage::set('local', $disk);
    ($this->knock)($other)->assertOk()->assertJson(['status' => 'received']); // con la misma firma
    expect(InboundEmail::withoutWorkspaceScope()->count())->toBe(2)->and(implode("\n", $lines))->not->toContain('Otro');
});

it('la clave y el secreto se ven una vez, quedan cifrados y al cambiarlos los de antes no sirven', function () {
    expect($this->door['url'])->toMatch('#^https://growth\.test/webhooks/mail/[A-Za-z0-9]{40}$#')->and($this->door['secret'])->toMatch('/^[a-f0-9]{64}$/');
    $key = Str::afterLast($this->door['url'], '/');
    $rows = DB::table('platform_settings')->whereIn('key', ['inbound.door_key', 'inbound.door_secret'])->get();
    expect($rows)->toHaveCount(2)->and($rows->pluck('value')->implode(' '))->not->toContain($key)->not->toContain($this->door['secret']);

    $old = $this->door;
    $this->door = MailDoor::create();
    ($this->knock)($this->mail('Hola'), over: ['url' => $old['url'], 'secret' => $old['secret']])->assertNotFound();
    ($this->knock)($this->mail('Hola'), over: ['secret' => $old['secret']])->assertForbidden();
    ($this->knock)($this->mail('Hola'))->assertOk();
    // Sin crearla, la puerta no existe.
    app(PlatformSettings::class)->save(['inbound.door_key' => null, 'inbound.door_secret' => null]);
    app(PlatformSettingsRuntime::class)->refresh();
    ($this->knock)($this->mail('Hola'))->assertNotFound();
    ($this->knock)($this->mail('Hola'), over: ['url' => 'https://growth.test/webhooks/mail/x', 'secret' => ''])->assertNotFound();
});

it('recibe uno del tope de Cloudflare: ni el hub, ni PHP ni Caddy lo cortan antes', function () {
    $most = 25 * 1024 * 1024;
    expect(WebhookBodyLimit::limitFor('/webhooks/mail/abc'))->toBeGreaterThanOrEqual($most);
    $infra = dirname(base_path()).'/infra';
    if (is_dir($infra)) {
        preg_match('/^post_max_size = (\S+)/m', (string) file_get_contents($infra.'/config/php/90-growth.ini'), $php);
        preg_match('/^\(app\) \{.*?max_size (\d+)MB/ms', (string) file_get_contents($infra.'/caddy/Caddyfile'), $caddy);
        expect(ini_parse_quantity($php[1]))->toBeGreaterThan($most)->and((int) $caddy[1] * 1_000_000)->toBeGreaterThan(ini_parse_quantity($php[1]));
    }
    $raw = $this->mail('Les mando el plano', also: fn ($m) => $m->attach(random_bytes(18_000_000), 'plano.pdf', 'application/pdf'));
    ($this->knock)($raw)->assertOk();
    expect($this->mailChats())->toHaveCount(1);
});

it('el Worker de la guía firma como lo revisa la app y es el mismo del documento', function () {
    $worker = (string) file_get_contents(resource_path('mail/cloudflare-worker.js'));
    expect($worker)->toContain('X-IGR-Recipient')->toContain('X-IGR-Timestamp')->toContain('X-IGR-Signature')->toContain('`${time}.${message.to}.${digest}`');
    $docs = dirname(base_path()).'/docs/despliegue.md';
    if (is_file($docs)) {
        expect((string) file_get_contents($docs))->toContain(trim($worker));
    }
    $node = trim((string) shell_exec('command -v node'));
    if ($node === '') {
        $this->markTestSkipped('Sin Node para correr el Worker.');
    }
    // El código tal cual, con un correo de mentira: lo que manda tiene que pasar la revisión de la app.
    $raw = $this->mail('Hola desde Cloudflare');
    $to = Mailboxes::address($this->box);
    $file = tempnam(sys_get_temp_dir(), 'igr').'.mjs';
    file_put_contents($file, $worker."\n".'const [raw, to, url, secret, status] = JSON.parse(process.argv[2]);
let sent = null;
globalThis.fetch = async (url, init) => { sent = { url, headers: init.headers, body: Buffer.from(init.body).toString("base64") }; return new Response("", { status }); };
let error = null;
try { await worker.email({ raw: new Blob([Buffer.from(raw, "base64")]).stream(), to }, { IGR_URL: url, IGR_SECRET: secret }); } catch (e) { error = e.message; }
console.log(JSON.stringify({ sent, error }));');
    $run = fn (int $status): array => json_decode((string) shell_exec($node.' '.escapeshellarg($file).' '.escapeshellarg((string) json_encode([base64_encode($raw), $to, $this->door['url'], $this->door['secret'], $status]))), true);
    $good = $run(200);
    $bad = $run(503);
    unlink($file);
    expect($good['error'])->toBeNull()->and($bad['error'])->toContain('503')->and($good['sent']['url'])->toBe($this->door['url'])->and(base64_decode($good['sent']['body']))->toBe($raw);
    $h = $good['sent']['headers'];
    $this->travelTo(CarbonImmutable::createFromTimestamp((int) $h['X-IGR-Timestamp']));
    ($this->knock)($raw, over: ['time' => $h['X-IGR-Timestamp'], 'signature' => $h['X-IGR-Signature'], 'to' => $h['X-IGR-Recipient']])->assertOk()->assertJson(['status' => 'received']);
});
