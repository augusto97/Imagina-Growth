<?php

use App\Domain\Backups\Restore\KeptTables;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Models\DataRequest;
use App\Domain\Sites\Jobs\SendSiteOrder;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/*
 * Volver a una copia (0.97.0, docs/despliegue.md §6.2). El cambio de las bases lo prueba infra/tests/restore; aquí, lo que la
 * app conserva y ordena: nadie recibe dos veces lo mismo, y lo que quedó sin dueño se va.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
    $this->since = '2026-12-14 08:00:00';
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->in = fn (callable $do) => app(CurrentWorkspace::class)->run($this->ws, $do);
    $this->contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'phone' => '+573001112233']));
    $this->message = fn (array $over = []) => ($this->in)(fn () => Message::query()->create([...[
        'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel' => 'whatsapp', 'direction' => 'out', 'kind' => 'marketing',
        'source_type' => 'campaign', 'status' => 'sent', 'idempotency_key' => Str::random(12), 'payload' => ['to' => '+573001112233'],
    ], ...$over]));
    $this->campaign = fn (string $status, array $over = []) => ($this->in)(function () use ($status, $over) {
        $campaign = Campaign::query()->create([...['workspace_id' => $this->ws->id, 'name' => 'Navidad '.$status, 'channel' => 'whatsapp', 'created_by' => $this->owner->id], ...$over]);
        DB::table('campaigns')->where('id', $campaign->id)->update(['status' => $status]);

        return $campaign->refresh();
    });
    $this->flow = ($this->in)(fn () => Flow::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Carrito', 'status' => 'active', 'trigger' => ['type' => 'event', 'event' => 'cart.abandoned']]));
    $this->run = fn (?string $next, string $key, array $over = []) => ($this->in)(fn () => FlowRun::query()->create([...[
        'workspace_id' => $this->ws->id, 'flow_id' => $this->flow->id, 'flow_version_id' => strtoupper((string) Str::ulid()), 'contact_id' => $this->contact->id, 'trigger_key' => $key, 'status' => FlowRun::WAITING,
        'started_at' => '2026-12-13 10:00:00', 'next_run_at' => $next, 'context' => [],
    ], ...$over]));
});

it('lo que se conserva existe en la base, con su clave para reemplazar y sin repetir una tabla', function () {
    Artisan::call('igr:restore:keep', ['since' => '2026-12-14T08:00:00Z']);
    $lines = array_filter(explode("\n", trim(Artisan::output())));

    expect($lines)->toHaveCount(count(KeptTables::since($this->since)));
    foreach ($lines as $line) {
        [$table, $where] = explode("\t", $line);
        expect(DB::table($table)->whereRaw("({$where})")->count())->toBeInt()
            ->and($where)->toContain($this->since)
            ->and(DB::select("SHOW INDEX FROM `{$table}` WHERE Non_unique = 0"))->not->toBeEmpty();
    }
    expect(Artisan::call('igr:restore:keep', ['since' => 'ayer no']))->toBe(1);
});

it('de los mensajes viejos solo se conserva lo que estaba esperando', function () {
    $keep = fn () => DB::table('messages')->whereRaw('('.KeptTables::since($this->since)['messages'].')')->pluck('id')->all();
    $old = ($this->message)();
    DB::table('messages')->where('id', $old->id)->update(['created_at' => '2026-10-01 10:00:00', 'sent_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-12-15 10:00:00']);
    $cancelled = ($this->message)(['status' => 'skipped']);
    DB::table('messages')->where('id', $cancelled->id)->update(['created_at' => '2026-12-13 10:00:00', 'updated_at' => '2026-12-14 10:00:00']);
    $sent = ($this->message)();
    DB::table('messages')->where('id', $sent->id)->update(['created_at' => '2026-11-20 10:00:00', 'sent_at' => '2026-12-14 09:00:00']);
    $new = ($this->message)();

    expect($keep())->toEqualCanonicalizing([$cancelled->id, $sent->id, $new->id]);
});

it('en el mismo servidor: quita lo que quedó sin dueño y no toca lo demás', function () {
    Queue::fake();
    $gone = strtoupper((string) Str::ulid());
    $kept = ($this->message)(['conversation_id' => $gone]);
    $nobody = ($this->message)();
    $orphanCampaign = ($this->message)(['status' => 'deferred', 'campaign_id' => $gone]);
    $sentCampaign = ($this->message)(['status' => 'sent', 'campaign_id' => $gone]);
    $other = ($this->message)();
    // Uno viejo sin dueño no es de esta restauración.
    $old = ($this->message)();
    DB::table('messages')->where('id', $old->id)->update(['contact_id' => $gone, 'created_at' => '2026-09-01 00:00:00', 'updated_at' => '2026-09-01 00:00:00']);
    DB::table('messages')->where('id', $nobody->id)->update(['contact_id' => $gone]);
    DB::table('messages')->where('id', $other->id)->update(['workspace_id' => $gone]);
    $run = ($this->run)('2026-12-14 10:00:00', 'k1');
    $lost = ($this->run)('2026-12-16 10:00:00', 'k2');
    DB::table('flow_runs')->where('id', $lost->id)->update(['flow_id' => $gone]);

    $this->artisan('igr:restore:settle', ['since' => '2026-12-14T08:00:00Z', '--kept' => true, '--stamp' => '20261214-080000'])->assertSuccessful();

    expect(DB::table('messages')->pluck('id')->all())->toEqualCanonicalizing([$kept->id, $sentCampaign->id, $old->id])
        ->and($kept->refresh()->conversation_id)->toBeNull()
        ->and(FlowRun::withoutGlobalScopes()->pluck('status', 'id')->all())->toBe([$run->id => FlowRun::WAITING])
        ->and(DB::table('audit_logs')->where('action', 'platform.backup_restored')->value('changes'))->toContain('20261214-080000');
});

it('una campaña que iba a salir o se estaba enviando la decide una persona', function () {
    Bus::fake([DeliverTeamNotice::class]);
    $due = ($this->campaign)(Campaign::SCHEDULED, ['send_at' => '2026-12-14 20:00:00']);
    $sending = ($this->campaign)(Campaign::SENDING);
    $later = ($this->campaign)(Campaign::SCHEDULED, ['send_at' => '2026-12-20 20:00:00']);
    $sent = ($this->campaign)(Campaign::SENT);

    $this->artisan('igr:restore:settle', ['since' => $this->since, '--kept' => true])
        ->expectsOutputToContain('Una campaña que ya tenía que haber salido quedó en borrador')
        ->expectsOutputToContain('Una campaña que se estaba enviando quedó en pausa')->assertSuccessful();

    expect($due->refresh()->status)->toBe(Campaign::DRAFT)->and($sending->refresh()->status)->toBe(Campaign::PAUSED)
        ->and($later->refresh()->status)->toBe(Campaign::SCHEDULED)->and($sent->refresh()->status)->toBe(Campaign::SENT);
    Bus::assertDispatchedTimes(DeliverTeamNotice::class, 2);
});

it('en un servidor nuevo: lo que ya tenía que haber salido no sale otra vez, y lo que falta por salir sí', function () {
    $queued = ($this->message)(['status' => 'queued']);
    $overdue = ($this->message)(['status' => 'deferred', 'deferred_until' => '2026-12-14 13:00:00']);
    $tomorrow = ($this->message)(['status' => 'deferred', 'deferred_until' => '2026-12-16 13:00:00']);
    $was = ($this->run)('2026-12-14 10:00:00', 'k1');
    $will = ($this->run)('2026-12-16 10:00:00', 'k2');
    $event = ($this->run)(null, 'k3');

    $this->artisan('igr:restore:settle', ['since' => $this->since])->expectsOutputToContain('Se detuvieron 3 mensajes pendientes')->assertSuccessful();

    expect($queued->refresh()->only(['status', 'policy_reason']))->toBe(['status' => 'skipped', 'policy_reason' => 'too_late'])
        ->and($overdue->refresh()->status)->toBe('skipped')->and($tomorrow->refresh()->status)->toBe('deferred')
        ->and($was->refresh()->only(['status', 'exit_reason']))->toBe(['status' => FlowRun::EXITED, 'exit_reason' => 'restored'])
        ->and($will->refresh()->status)->toBe(FlowRun::WAITING)->and($event->refresh()->status)->toBe(FlowRun::WAITING);
});

it('a quien pidió borrar sus datos después de la copia le queda la solicitud para borrarlo otra vez', function () {
    $row = (array) DB::table('contacts')->where('id', $this->contact->id)->first();
    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact, $this->owner->id));
    expect(DB::table('contacts')->where('id', $row['id'])->exists())->toBeFalse();
    DB::table('contacts')->insert($row); // volvió con la copia

    $this->artisan('igr:restore:settle', ['since' => $this->since, '--kept' => true])->expectsOutputToContain('Volvió una persona que había pedido borrar sus datos')->assertSuccessful();

    $request = DataRequest::withoutGlobalScopes()->where('contact_id', $row['id'])->sole();
    expect($request->kind)->toBe('delete')->and($request->status)->toBe('pending')->and($request->evidence['origin'])->toBe('restored')
        ->and(DB::table('contacts')->where('id', $row['id'])->exists())->toBeTrue();

    // Otra vez no la repite.
    $this->artisan('igr:restore:settle', ['since' => $this->since, '--kept' => true])->assertSuccessful();
    expect(DataRequest::withoutGlobalScopes()->where('contact_id', $row['id'])->count())->toBe(1);
});

it('las tiendas mandan otra vez sus pedidos, y una web sin plugin no', function () {
    Queue::fake();
    [$store] = $this->connectedSite($this->ws);
    $this->scriptSite($this->ws);

    $this->artisan('igr:restore:settle', ['since' => $this->since, '--kept' => true])->expectsOutputToContain('Una tienda va a mandar otra vez sus pedidos')->assertSuccessful();

    Queue::assertPushed(SendSiteOrder::class, 1);
    Queue::assertPushed(fn (SendSiteOrder $job) => $job->siteId === $store->id && $job->command === 'backfill.start' && $job->args === ['from' => '2026-12-13']);
});

it('vacía las colas y los índices, y deja lo que cuenta cuántos mensajes recibió cada persona', function () {
    Queue::fake();
    $redis = Redis::connection();
    $redis->rpush('queues:default', 'x');
    $redis->zadd('queues:campaigns:delayed', 1, 'x');
    $redis->set('ws:9:triggers:@built', '1');
    $redis->set('ws:9:freq:prueba', '2');
    try {
        $this->artisan('igr:restore:settle', ['since' => $this->since, '--kept' => true])->assertSuccessful();
        expect($redis->exists('queues:default'))->toBe(0)->and($redis->exists('queues:campaigns:delayed'))->toBe(0)
            ->and($redis->exists('ws:9:triggers:@built'))->toBe(0)->and($redis->get('ws:9:freq:prueba'))->toBe('2');
    } finally {
        $redis->del('ws:9:freq:prueba');
    }
});
