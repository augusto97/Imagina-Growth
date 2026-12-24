<?php

namespace Tests\Feature\Flows\Support;

use App\Analytics\Ch;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Health\ReviewFlowHealth;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowHealthCheck;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Notices\Models\Notice;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/**
 * El estado de las automatizaciones (0.89.0): un jueves sin festivos cerca, la web mandando datos y automatizaciones encendidas hace meses
 * con las entradas que se pidan.
 */
trait HealthFixtures
{
    use FlowFixtures;

    public function healthWorld(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-26 10:00:00', 'America/Bogota'));
        $this->flowWorld();
        $this->siteWorks();
    }

    public function in(callable $fn): mixed
    {
        return app(CurrentWorkspace::class)->run($this->ws, $fn);
    }

    /** La web manda datos (su aviso de cada hora). */
    public function siteWorks(): void
    {
        $this->site->forceFill(['connected_at' => now()->subYear(), 'last_event_at' => now(), 'last_seen_at' => now(), 'health' => ['heartbeat_at' => now()->utc()->toDateTimeString()]])->save();
    }

    /** La web no manda nada desde entonces. */
    public function siteSilentSince(CarbonImmutable $at): void
    {
        $this->site->forceFill(['last_event_at' => $at, 'last_seen_at' => $at, 'health' => ['heartbeat_at' => $at->utc()->toDateTimeString()]])->save();
    }

    /**
     * Una automatización encendida hace 90 días (o los que se digan), con un correo de agradecimiento.
     *
     * @param  array<string, mixed>|string  $trigger  el evento o el disparador entero
     * @param  array<string, mixed>  $more
     */
    public function liveFlow(array|string $trigger = 'cart.abandoned', string $name = 'Carrito', int $days = 90, array $more = []): Flow
    {
        return $this->in(function () use ($trigger, $name, $days, $more): Flow {
            $flow = app(SaveFlow::class)->handle(null, $more + [
                'name' => $name, 'trigger' => is_string($trigger) ? ['type' => 'event', 'event' => $trigger] : $trigger, 'reentry_policy' => ['mode' => 'always'],
                'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'em1', 'type' => 'send_email', 'config' => ['template_key' => 'post_purchase', 'kind' => 'marketing']]], 'edges' => [['from' => 'trigger', 'to' => 'em1']]],
            ])['flow'];
            app(PublishFlow::class)->handle($flow);
            $flow = app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);
            $since = now()->subDays($days);
            DB::table('flow_versions')->where('flow_id', $flow->id)->update(['published_at' => $since]);
            $flow->forceFill(['activated_at' => $since, 'resumed_at' => $since])->save();

            return $flow->refresh();
        });
    }

    /**
     * Entradas de otras personas, una en cada momento.
     *
     * @param  list<CarbonImmutable>  $at
     * @param  array<string, mixed>  $more
     * @return list<string> los contactos
     */
    public function entered(Flow $flow, array $at, array $more = []): array
    {
        $people = [];
        $rows = [];
        foreach ($at as $moment) {
            $people[] = $contact = strtoupper((string) Str::ulid());
            $rows[] = $more + [
                'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $flow->workspace_id, 'flow_id' => $flow->id, 'flow_version_id' => $flow->current_version_id, 'contact_id' => $contact,
                'status' => 'completed', 'trigger_key' => 'event:'.Str::uuid7(), 'context' => json_encode(['trigger' => $flow->triggerEvent(), 'site_id' => $this->site->id, 'props' => []]), 'is_holdout' => false,
                'started_at' => $moment->utc(), 'ended_at' => $moment->addMinute()->utc(), 'exit_reason' => 'completed', 'created_at' => $moment->utc(), 'updated_at' => $moment->utc(),
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('flow_runs')->insert($chunk);
        }

        return $people;
    }

    /** @return list<CarbonImmutable> cada tantos días hasta esa fecha, desde hace diez semanas (más que los 60 días que se miran) */
    public function daily(CarbonImmutable $until, int $days = 70, int $every = 1): array
    {
        $out = [];
        for ($i = $days; $i >= 0; $i -= $every) {
            $out[] = $until->subDays($i);
        }

        return $out;
    }

    public function bogota(string $at): CarbonImmutable
    {
        return CarbonImmutable::parse($at, 'America/Bogota');
    }

    /**
     * Eventos como los deja la ingesta en ClickHouse.
     *
     * @param  list<array{at: CarbonImmutable, contact?: string, props?: array<string, mixed>, received?: CarbonImmutable, source?: string}>  $rows
     */
    public function arrivedEvents(string $event, array $rows): void
    {
        app(Ch::class)->insert('events', array_map(fn (array $row): array => [
            'workspace_id' => $this->ws->refresh()->ch_id, 'site_id' => $this->site->refresh()->ch_id, 'event_id' => (string) Str::uuid7(), 'event' => $event,
            'occurred_at' => $row['at']->utc()->format('Y-m-d H:i:s.v'), 'received_at' => ($row['received'] ?? $row['at'])->utc()->format('Y-m-d H:i:s.v'),
            'source_type' => $row['source'] ?? 'server', 'contact_id' => $row['contact'] ?? '', 'properties' => (object) ($row['props'] ?? []),
        ], $rows));
    }

    /** La revisión sigue con las demás si una falla; aquí, ninguna puede fallar. */
    public function review(): void
    {
        $failed = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$failed): void {
            $failed = $log->message === KeepGoing::LOG ? [...$failed, $log->context] : $failed;
        });
        $this->in(fn () => app(ReviewFlowHealth::class)->handle($this->ws));
        expect($failed)->toBe([]);
    }

    public function check(Flow $flow): ?FlowHealthCheck
    {
        return $this->in(fn () => FlowHealthCheck::query()->find($flow->id));
    }

    /** @return Collection<int, Notice> */
    public function stopNotices(): Collection
    {
        return $this->in(fn () => Notice::query()->where('kind', 'flow.stopped')->orderBy('id')->get());
    }

    /** Lo que dice la lista de esa automatización. */
    public function healthOf(Flow $flow): array
    {
        return collect($this->actingAs($this->owner)->getJson($this->api())->assertOk()->json('data'))->firstWhere('id', $flow->publicId())['health'];
    }

    public function lastRun(Flow $flow): ?FlowRun
    {
        return $this->in(fn () => FlowRun::query()->where('flow_id', $flow->id)->orderByDesc('started_at')->first());
    }
}
