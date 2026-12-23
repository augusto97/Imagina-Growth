<?php

use App\Analytics\Ch;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Jobs\EraseActivity;
use App\Domain\Privacy\Models\DataRequest;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * Borrar los datos de una persona no puede quedar a medias y verse como terminado (0.84.0, K2; cumplimiento.md §9): lo de
 * MariaDB se borra en la petición y lo de ClickHouse en un trabajo que se repite hasta terminar. Solo entonces la
 * solicitud queda atendida. Y `igr:privacy:finish` termina los que quedaron a medias con versiones anteriores.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
    $this->postSigned($this->site, $this->secret, [
        $this->envelope($this->site, 'order.paid', ['order' => $this->orderSnapshot([])], ['identity' => ['anonymous_id' => 'anon-ana']]),
        $this->envelope($this->site, 'order.paid', ['order' => $this->orderSnapshot(['order_id' => '1235', 'number' => '1235', 'customer_ref' => 'wc:78', 'billing' => ['first_name' => 'Luis', 'email' => 'luis@ejemplo.com', 'phone' => '310 555 6677']])], ['identity' => ['anonymous_id' => 'anon-luis']]),
    ]);
    $this->runWorker();
    $this->in = fn (Closure $do) => app(CurrentWorkspace::class)->run($this->ws, $do);
    $this->ana = ($this->in)(fn () => Contact::query()->where('id', DB::table('contact_identities')->where('value', 'anon-ana')->value('contact_id'))->firstOrFail());
    $this->luis = ($this->in)(fn () => Contact::query()->whereKeyNot($this->ana->id)->firstOrFail());
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->good = app(Ch::class);
    $this->down = fn () => app()->instance(Ch::class, new Ch('http://127.0.0.1:1', $this->good->database(), 'default', '', 2));
    $this->up = fn () => app()->instance(Ch::class, $this->good);
    $this->left = fn (string $contact, string $anon) => (int) $this->chRows($this->ws, "SELECT count() AS c FROM events WHERE workspace_id = {workspace_id:UInt32} AND (contact_id = '{$contact}' OR anonymous_id = '{$anon}')")[0]['c'];
    $this->mapped = fn (string $contact) => (int) $this->chRows($this->ws, "SELECT count() AS c FROM identity_map WHERE workspace_id = {workspace_id:UInt32} AND contact_id = '{$contact}'")[0]['c'];
    $this->ask = fn () => (string) $this->actingAs($this->owner)->postJson("{$this->api}/contacts/{$this->ana->publicId()}/data-requests", ['kind' => 'delete'])->assertCreated()->json('id');
    $this->erase = fn (string $id) => $this->actingAs($this->owner)->postJson("{$this->api}/data-requests/{$id}/execute", ['confirm' => 'BORRAR']);
    $this->request = fn (string $id) => ($this->in)(fn () => DataRequest::findByPublicId($id));
    $this->audits = fn () => DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'contact.deleted')->get();
});

afterEach(fn () => ($this->up)());

it('con ClickHouse caído la persona se borra, la solicitud dice que falta algo y se termina sola cuando vuelve', function () {
    expect(($this->left)($this->ana->id, 'anon-ana'))->toBeGreaterThan(0);
    $id = ($this->ask)();
    Log::spy();
    ($this->down)();
    ($this->erase)($id)->assertOk()->assertJsonPath('status', 'erasing')->assertJsonPath('completed_at', null)->assertJsonPath('contact_id', null)->assertJsonPath('result', []);
    ($this->up)();

    expect(($this->in)(fn () => Contact::query()->withTrashed()->whereKey($this->ana->id)->exists()))->toBeFalse()
        ->and(($this->left)($this->ana->id, 'anon-ana'))->toBeGreaterThan(0);
    // Quién la borró queda en la auditoría al hacerlo, no cuando ClickHouse termine.
    $audit = ($this->audits)();
    expect($audit)->toHaveCount(1)->and($audit[0]->user_id)->toBe($this->owner->id)->and($audit[0]->changes)->toContain('"contacts"');
    // Lo que falta borrar queda anotado, cifrado, y no sale por la API.
    $raw = (string) DB::table('data_requests')->value('erase_pending');
    expect($raw)->not->toBe('')->not->toContain($this->ana->id)->not->toContain('anon-ana');
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c = []) => $m === 'igr.privacy.erase_retry' && ! str_contains((string) json_encode($c), $this->ana->id));

    // Volver a tocar «Borrar» no la da por atendida «sin datos»: sigue faltando lo mismo.
    ($this->down)();
    ($this->erase)($id)->assertOk()->assertJsonPath('status', 'erasing');
    ($this->up)();
    expect(($this->request)($id)->evidence)->not->toHaveKey('result');

    $this->travel(20)->minutes();
    $this->artisan('igr:privacy:finish')->assertSuccessful();
    $done = ($this->request)($id);
    expect($done->status)->toBe('completed')->and($done->completed_at)->not->toBeNull()->and($done->getRawOriginal('erase_pending'))->toBeNull()
        ->and($done->evidence['deleted']['contacts'])->toBe(1)->and($done->evidence['deleted']['events'])->toBeGreaterThan(0)
        ->and(($this->left)($this->ana->id, 'anon-ana'))->toBe(0)->and(($this->mapped)($this->ana->id))->toBe(0)
        ->and(($this->left)($this->luis->id, 'anon-luis'))->toBeGreaterThan(0)->and(($this->mapped)($this->luis->id))->toBe(1);
    $this->artisan('igr:privacy:finish')->assertSuccessful();
    expect(($this->audits)())->toHaveCount(1);
    ($this->erase)($id)->assertUnprocessable();
});

it('con todo en marcha queda atendida enseguida, y el trabajo se reintenta solo', function () {
    Cache::put('ws:'.$this->ws->id.':anon:anon-ana', $this->ana->id);
    Queue::fake([EraseActivity::class]);
    $id = ($this->ask)();
    ($this->erase)($id)->assertOk()->assertJsonPath('status', 'erasing');
    // El navegador de la persona deja de apuntar a su perfil desde ya, no cuando ClickHouse termine.
    expect(Cache::get('ws:'.$this->ws->id.':anon:anon-ana'))->toBeNull();
    Queue::assertPushed(EraseActivity::class, 1);
    $job = Queue::pushed(EraseActivity::class)[0];
    expect($job->tries)->toBeGreaterThan(5)->and(serialize($job))->not->toContain('anon-ana');
    ($this->in)(fn () => app()->call([$job, 'handle']));
    expect(($this->request)($id)->status)->toBe('completed')->and(($this->left)($this->ana->id, 'anon-ana'))->toBe(0);
});

it('dos personas tocan «Borrar» a la vez: no se pierde qué falta por borrar', function () {
    $id = ($this->ask)();
    ($this->down)();
    ($this->erase)($id)->assertOk();
    $pending = ($this->request)($id)->erase_pending;
    // La segunda petición ya había leído a la persona cuando la primera la borró.
    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->ana, $this->owner->id, ($this->request)($id)));
    ($this->up)();
    expect(($this->request)($id)->erase_pending)->toBe($pending)->and($pending['anonymous'])->toBe(['anon-ana'])->and($pending['contacts'])->toBe([$this->ana->id]);
});

it('termina los borrados que quedaron a medias antes de la 0.84.0, sin tocar a nadie más', function (string $state) {
    // Como quedaban: la persona ya no está en MariaDB, su actividad sigue en ClickHouse y la solicitud se dio por atendida.
    $id = ($this->ask)();
    DB::table('suppressions')->insert(['workspace_id' => $this->ws->id, 'channel' => 'email', 'value_bidx' => str_repeat('a', 64), 'reason' => 'erased', 'created_at' => now()->addMinute()]);
    DB::table('contact_identities')->where('contact_id', $this->ana->id)->delete();
    DB::table('contacts')->where('id', $this->ana->id)->delete();
    DB::table('data_requests')->update(['contact_id' => null] + ($state === 'completed' ? ['status' => 'completed', 'completed_at' => now(), 'evidence' => json_encode(['origin' => 'panel', 'result' => 'sin datos de esa persona'])] : []));
    // Alguien que se unió a otro perfil sigue en la base (en la papelera): su historia no se toca.
    $merged = strtoupper((string) Str::ulid());
    ($this->in)(fn () => DB::table('contacts')->insert(['id' => $merged, 'workspace_id' => $this->ws->id, 'merged_into_id' => $this->luis->id, 'deleted_at' => now(), 'created_at' => now(), 'updated_at' => now()]));
    // Y quien no está en la base pero escribió después del borrado (una copia de seguridad restaurada, por ejemplo), tampoco.
    $later = strtoupper((string) Str::ulid());
    $row = fn (string $contact, string $anon, $received) => ['workspace_id' => $this->ws->ch_id, 'site_id' => $this->site->ch_id, 'event_id' => (string) Str::uuid7(), 'event' => 'page.viewed', 'source_type' => 'browser',
        'contact_id' => $contact, 'anonymous_id' => $anon, 'occurred_at' => now()->format('Y-m-d H:i:s.v'), 'received_at' => $received->format('Y-m-d H:i:s.v')];
    $this->good->insert('events', [$row($merged, 'anon-unida', now()), $row($later, 'anon-nueva', now()->addDays(2)), $row('', 'anon-ana', now())]);
    // Otro negocio con lo mismo, sin solicitudes: no se mira.
    $other = $this->workspaceFor($this->userWith2fa(), 'Otra');
    $this->good->insert('events', [['workspace_id' => $other->refresh()->ch_id] + $row($this->ana->id, 'anon-ana', now())]);

    $this->travel(2)->hours();
    $this->artisan('igr:privacy:finish', ['--dry-run' => true])->expectsOutputToContain('1')->assertSuccessful();
    expect(($this->left)($this->ana->id, 'anon-ana'))->toBeGreaterThan(0);
    $this->artisan('igr:privacy:finish')->assertSuccessful();

    expect(($this->left)($this->ana->id, 'anon-ana'))->toBe(0)->and(($this->mapped)($this->ana->id))->toBe(0)
        ->and(($this->left)($merged, 'anon-unida'))->toBe(1)->and(($this->left)($later, 'anon-nueva'))->toBe(1)
        ->and(($this->left)($this->luis->id, 'anon-luis'))->toBeGreaterThan(0);
    expect((int) $this->chRows($other, 'SELECT count() AS c FROM events WHERE workspace_id = {workspace_id:UInt32}')[0]['c'])->toBe(1);
    $done = ($this->request)($id);
    expect($done->status)->toBe('completed')->and($done->evidence)->not->toHaveKey('result')->and($done->evidence['deleted']['events'])->toBeGreaterThan(1)
        ->and(($this->audits)())->toHaveCount(1);
    // Una sola vez: la siguiente vuelta no vuelve a buscar.
    $this->good->insert('events', [$row(strtoupper((string) Str::ulid()), 'anon-suelta', now()->subDay())]);
    $this->artisan('igr:privacy:finish')->assertSuccessful();
    expect((int) $this->chRows($this->ws, "SELECT count() AS c FROM events WHERE workspace_id = {workspace_id:UInt32} AND anonymous_id = 'anon-suelta'")[0]['c'])->toBe(1);
})->with(['completed', 'pending']);

it('una solicitud de alguien que nunca estuvo en la base se atiende como siempre y no busca nada', function () {
    $this->signedJson('POST', '/v1/s/privacy/requests', $this->site, $this->secret, ['kind' => 'delete', 'email' => 'nadie@ejemplo.com'])->assertStatus(202);
    $id = (string) $this->actingAs($this->owner)->getJson("{$this->api}/data-requests")->json('data.0.id');
    $this->artisan('igr:privacy:finish')->assertSuccessful();
    expect(($this->request)($id)->status)->toBe('pending');
    ($this->erase)($id)->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('result.result', 'sin datos de esa persona');
    expect(($this->left)($this->ana->id, 'anon-ana'))->toBeGreaterThan(0)->and(($this->left)($this->luis->id, 'anon-luis'))->toBeGreaterThan(0);
});

it('lo que pidió alguien que nunca estuvo no se cruza con el borrado a medias de otra persona', function () {
    // Pidió desde el formulario y no está en la base: su solicitud sigue esperando a que el equipo la mire.
    $this->signedJson('POST', '/v1/s/privacy/requests', $this->site, $this->secret, ['kind' => 'delete', 'email' => 'nadie@ejemplo.com'])->assertStatus(202);
    $stranger = (string) $this->actingAs($this->owner)->getJson("{$this->api}/data-requests")->json('data.0.id');
    // Y el borrado de Ana espera a ClickHouse: el comando no lo toma por uno de antes.
    $id = ($this->ask)();
    ($this->down)();
    ($this->erase)($id)->assertOk()->assertJsonPath('status', 'erasing');
    ($this->up)();
    Queue::fake([EraseActivity::class]);
    $this->artisan('igr:privacy:finish')->expectsOutputToContain('antes: 0')->assertSuccessful();
    expect(($this->request)($stranger)->status)->toBe('pending')->and(($this->request)($stranger)->erase_pending)->toBeNull()
        ->and(($this->request)($id)->erase_pending['contacts'])->toBe([$this->ana->id]);
});

it('si faltan muchas más personas de las que explican las solicitudes, no borra a nadie y lo deja anotado', function () {
    ($this->ask)();
    DB::table('contact_identities')->where('contact_id', $this->ana->id)->delete();
    DB::table('contacts')->where('id', $this->ana->id)->delete();
    DB::table('data_requests')->update(['contact_id' => null, 'status' => 'completed', 'completed_at' => now(), 'evidence' => json_encode(['result' => 'sin datos de esa persona'])]);
    $this->good->insert('events', array_map(fn (int $i) => ['workspace_id' => $this->ws->ch_id, 'site_id' => $this->site->ch_id, 'event_id' => (string) Str::uuid7(), 'event' => 'page.viewed', 'source_type' => 'browser',
        'contact_id' => strtoupper((string) Str::ulid()), 'anonymous_id' => "anon-{$i}", 'occurred_at' => now()->format('Y-m-d H:i:s.v'), 'received_at' => now()->format('Y-m-d H:i:s.v')], range(1, 12)));
    Log::spy();
    $this->travel(1)->hours();
    $this->artisan('igr:privacy:finish')->assertSuccessful();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c = []) => $m === 'igr.privacy.leftovers_unclear' && $c['people'] === 13);
    expect(($this->left)($this->ana->id, 'anon-ana'))->toBeGreaterThan(0)->and((int) $this->chRows($this->ws, "SELECT count() AS c FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'page.viewed'")[0]['c'])->toBe(12);
});
