<?php

declare(strict_types=1);

namespace App\Domain\Flows\Health;

use App\Domain\Flows\Jobs\ReviewFlowHealthJob;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowHealthCheck;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Says\SaysHealth;
use App\Domain\Flows\Support\FlowAttention;
use App\Domain\Flows\Support\FlowChannels;
use App\Domain\Flows\Support\FlowGone;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * El estado de una automatización activa, en palabras (0.89.0, docs/diseno/se-mantiene-solo.md §3.1): **funcionando**, **por revisar**, **no
 * está enviando** o **esperando**, con lo que pasa y el botón que lo arregla. Lo usan la lista, la propia automatización y «Para hoy».
 *
 * Junta lo que se sabe al momento (le falta un canal, la conexión o la plantilla fallan, el otro sistema no responde: `FlowAttention`) con lo
 * que encontró la última revisión (`flow_health`, `ReviewFlowHealth`), que es lo pesado y corre en la cola. Lo de la revisión deja de valer en
 * cuanto vuelve a entrar alguien, se enciende o se publica otra versión. Con todo bien son tres consultas para toda la lista.
 *
 * @phpstan-type Health array{state: string, cause: string|null, message: string, hint: string|null, action: array{label: string, path: string}|null, since: string|null, failing: list<int>, can_accept: bool}
 */
final class FlowHealth
{
    public const WORKING = 'working';

    public const REVIEW = 'review';

    public const STOPPED = 'stopped';

    public const WAITING = 'waiting';

    /** Con alguien en estos días, está funcionando. */
    public const RECENT_DAYS = 30;

    /** Cada cuánto se puede volver a revisar al abrir la lista. */
    private const FRESH_SECONDS = 600;

    private const BROKEN = [FlowSilence::SITE, FlowSilence::SEGMENT_GONE, FlowSilence::UNKNOWN];

    /**
     * @param  Collection<int, Flow>  $flows  las activas
     * @param  Collection<string, FlowVersion>  $versions  la que está enviando cada una, por `flow_id` (`versions()`)
     * @param  array<string, array{week: int, month: int}>|null  $people  personas de los últimos 7 y 30 días, si ya se contaron (`people()`)
     * @return array<string, Health>
     */
    public static function of(Workspace $workspace, Collection $flows, Collection $versions, ?FlowChannels $connected = null, ?array $people = null): array
    {
        if ($flows->isEmpty()) {
            return [];
        }
        $checks = self::standing($flows, $versions);
        $graphs = [];
        foreach ($flows as $flow) {
            $graph = $versions->get($flow->id)?->graph;
            $graphs[(string) $flow->id] = is_array($graph) ? $graph : null;
        }
        $connected ??= FlowChannels::connected();
        $attention = FlowAttention::of($workspace, $graphs);
        // Lo que tenía elegido y ya no existe (0.93.0). Si por eso no hace nada, va primero: con la conexión arreglada seguiría sin entrar nadie.
        foreach (FlowGone::of($workspace, $flows, $graphs) as $id => $gone) {
            $attention[$id] = $gone['all'] ? $gone : $attention[$id] ?? $gone;
        }
        $says = app(SaysHealth::class)->of($workspace, $flows, $graphs); // «Si el cliente dice…» sin IA que lea (0.93.0)
        $people ??= self::people($workspace, array_keys($graphs));
        $timezone = (string) ($workspace->timezone ?: 'America/Bogota');
        $out = [];
        foreach ($flows as $flow) {
            $id = (string) $flow->id;
            $out[$id] = self::one($flow, $graphs[$id], $connected, $attention[$id] ?? null, $says[$id] ?? null, $checks[$id] ?? null, $people[$id] ?? ['week' => 0, 'month' => 0], $timezone);
        }

        return $out;
    }

    /**
     * El de una sola; null si no está encendida.
     *
     * @return Health|null
     */
    public static function single(Workspace $workspace, Flow $flow): ?array
    {
        if (! $flow->isActive() || $flow->current_version_id === null) {
            return null;
        }
        $flows = collect([$flow]);

        return self::of($workspace, $flows, self::versions($flows))[(string) $flow->id] ?? null;
    }

    /** ¿Se le puede decir «Es normal»? No si hay algo que arreglar: la web, el grupo borrado o lo que no sabemos explicar. */
    public static function canAccept(FlowHealthCheck $check): bool
    {
        return $check->state === self::STOPPED && $check->alarm && ! in_array($check->cause, self::BROKEN, true);
    }

    /**
     * La versión que está enviando cada una.
     *
     * @param  Collection<int, Flow>  $flows
     * @return Collection<string, FlowVersion>
     */
    public static function versions(Collection $flows): Collection
    {
        $ids = $flows->pluck('current_version_id')->filter();

        return $ids->isEmpty() ? collect() : FlowVersion::query()->whereIn('id', $ids)->get(['id', 'flow_id', 'graph', 'published_at'])->keyBy('flow_id');
    }

    /**
     * Personas que entraron a cada una en los últimos 7 y 30 días, sin las pruebas ni el grupo de control.
     *
     * @param  list<string>  $flowIds
     * @return array<string, array{week: int, month: int}>
     */
    public static function people(Workspace $workspace, array $flowIds): array
    {
        $rows = DB::table('flow_runs')->where('workspace_id', $workspace->id)->whereIn('flow_id', $flowIds)->where('started_at', '>=', now()->subDays(self::RECENT_DAYS))
            ->where(fn ($q) => $q->whereNull('trigger_key')->orWhere('trigger_key', 'not like', 'test:%'))
            ->selectRaw('flow_id, '.self::PEOPLE, [now()->subDays(7)])->groupBy('flow_id')->get();
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->flow_id] = ['week' => (int) $row->week, 'month' => (int) $row->month];
        }

        return $out;
    }

    /** Las dos cuentas en una consulta de `flow_runs` de los últimos 30 días; el primer dato es desde cuándo va la semana. */
    public const PEOPLE = 'COUNT(DISTINCT CASE WHEN is_holdout = 0 AND started_at >= ? THEN contact_id END) AS week, COUNT(DISTINCT CASE WHEN is_holdout = 0 THEN contact_id END) AS month';

    /** Al abrir la lista: si lo guardado tiene más de diez minutos, se vuelve a revisar en la cola. */
    public static function refresh(Workspace $workspace): void
    {
        $key = RedisKey::for($workspace->id, 'flow-health:asked');
        if (Cache::has($key)) {
            return;
        }
        $active = Flow::query()->where('status', Flow::ACTIVE)->whereNotNull('current_version_id')->count();
        $fresh = FlowHealthCheck::query()->where('checked_at', '>=', now()->subSeconds(self::FRESH_SECONDS))->count();
        Cache::put($key, 1, self::FRESH_SECONDS);
        if ($active > $fresh) {
            ReviewFlowHealthJob::dispatch($workspace->id);
        }
    }

    /** Volvió a entrar alguien: si había dejado de enviar, se revisa ya para quitar el aviso. */
    public static function entered(Flow $flow, string $triggerKey): void
    {
        try {
            if (Str::startsWith($triggerKey, ['event:', 'webhook:']) && FlowHealthCheck::query()->whereKey($flow->id)->where('state', self::STOPPED)->exists()) {
                ReviewFlowHealthJob::dispatch($flow->workspace_id);
            }
        } catch (Throwable $e) {
            report($e); // la persona ya entró: la revisión del día quita el aviso
        }
    }

    /**
     * Lo primero es lo que más se pierde: nada sale, nadie entra, sale a medias, espera a Meta y, si todo va bien, cuánta gente ha entrado.
     *
     * @param  array<string, mixed>|null  $graph
     * @param  array{kind: string, waiting: bool, message: string, path: string, blocked: int, all?: bool}|null  $attention
     * @param  array{stops: bool, message: string, label: string, path: string, shared: bool}|null  $says
     * @param  array{week: int, month: int}  $people
     * @return Health
     */
    private static function one(Flow $flow, ?array $graph, FlowChannels $connected, ?array $attention, ?array $says, ?FlowHealthCheck $check, array $people, string $timezone): array
    {
        $stuck = $connected->stuck($graph);
        $missing = array_values($stuck);
        $blocked = ($attention['blocked'] ?? 0) + self::messages($graph, $stuck);
        $nothing = $attention['all'] ?? $blocked >= self::messages($graph);
        $down = match (true) {
            // Hay WhatsApp, pero no el número que eligió ese paso.
            $missing !== [] && $missing[0] === 'whatsapp' && $connected->has('whatsapp') => [FlowAttention::CHANNEL, __('El número de WhatsApp que elegiste ya no está conectado: elige otro o déjalo en automático.'),
                __('Elegir otro número'), 'flujos/'.$flow->publicId().'?paso='.array_key_first($stuck)],
            $missing !== [] => [FlowAttention::CHANNEL, __('No tienes conectado :channel, y sus mensajes salen por ahí.', ['channel' => FlowChannels::name($missing[0])]), __('Conectar'), 'conexiones'],
            $attention !== null && ! $attention['waiting'] => [$attention['kind'], $attention['message'], match ($attention['kind']) {
                FlowAttention::CHANNEL => __('Ver la conexión'), FlowAttention::TEMPLATE => __('Ver el mensaje'), FlowGone::KIND => __('Elegir otro'), default => __('Ver el paso'),
            }, $attention['path']],
            default => null,
        };
        if ($down !== null && $nothing) {
            return self::live(self::STOPPED, ...$down);
        }
        if ($says !== null && $says['stops']) {
            return self::live(self::STOPPED, SaysHealth::CAUSE, $says['message'], $says['label'], $says['path']);
        }
        $found = fn (FlowHealthCheck $check): array => ['state' => $check->state, 'cause' => $check->cause]
            + FlowHealthText::cause($flow, (string) $check->cause, (array) $check->facts, $check->since !== null ? CarbonImmutable::instance($check->since) : null, $timezone)
            + ['since' => $check->since?->toIso8601String(), 'failing' => array_values(array_map(intval(...), (array) ($check->facts['failing'] ?? []))),
                'can_accept' => self::canAccept($check)];
        if ($check?->state === self::STOPPED) {
            return $found($check);
        }
        if ($down !== null) {
            return self::live(self::REVIEW, ...$down);
        }
        if ($says !== null) {
            return self::live(self::REVIEW, SaysHealth::CAUSE, $says['message'], $says['label'], $says['path']);
        }
        if ($check?->state === self::REVIEW) {
            return $found($check);
        }
        $state = $people['month'] > 0 ? self::WORKING : self::WAITING;
        if ($attention !== null) {
            return self::live($nothing ? self::WAITING : $state, $attention['kind'], $attention['message'], __('Ver el mensaje'), $attention['path']);
        }
        if ($check?->cause !== null && $state === self::WAITING) {
            return $found($check);
        }

        return ['state' => $state, 'cause' => null] + FlowHealthText::calm($flow, (array) ($check->facts ?? []), $people['week'], $people['month'], $timezone) + ['since' => null, 'failing' => [], 'can_accept' => false];
    }

    /**
     * Cuántos pasos de una automatización le escriben a la persona; con `$stuck`, solo los que no pueden salir.
     *
     * @param  array<string, mixed>|null  $graph
     * @param  array<string, string>|null  $stuck  paso → canal que le falta (`FlowChannels::stuck`)
     */
    private static function messages(?array $graph, ?array $stuck = null): int
    {
        return count(array_filter((array) ($graph['nodes'] ?? []), fn ($node): bool => is_array($node) && in_array($node['type'] ?? null, FlowDelivery::SENDS, true)
            && ($stuck === null || isset($stuck[(string) ($node['id'] ?? '')]))));
    }

    /**
     * Lo de la última revisión que todavía vale: ni se encendió ni se publicó después, y no ha vuelto a entrar nadie a la que había parado.
     *
     * @param  Collection<int, Flow>  $flows
     * @param  Collection<string, FlowVersion>  $versions
     * @return array<string, FlowHealthCheck>
     */
    private static function standing(Collection $flows, Collection $versions): array
    {
        $checks = FlowHealthCheck::query()->whereIn('flow_id', $flows->pluck('id'))->get()->keyBy('flow_id');
        $out = [];
        foreach ($flows as $flow) {
            $check = $checks->get($flow->id);
            $at = $check?->checked_at;
            if ($at !== null && ! $flow->resumed_at?->gt($at) && ! $versions->get($flow->id)?->published_at?->gt($at)) {
                $out[(string) $flow->id] = $check;
            }
        }
        // Solo se pregunta por las que habían parado o nunca habían tenido a nadie: ¿entró alguien después de revisarla?
        $quiet = [];
        foreach ($out as $id => $check) {
            if ($check->checked_at !== null && ($check->state === self::STOPPED || ($check->state === self::WAITING && $check->cause !== null))) {
                $quiet[$id] = $check->checked_at->toIso8601String();
            }
        }
        if ($quiet !== []) {
            // Con la revisión más vieja como fecha fija, la base usa el índice; el resto se compara aquí.
            $rows = DB::table('flow_runs')->where('workspace_id', (string) $flows->first()?->workspace_id)->whereIn('flow_id', array_keys($quiet))
                ->where('started_at', '>', CarbonImmutable::parse(min($quiet))->utc())->where(fn ($q) => $q->where('trigger_key', 'like', 'event:%')->orWhere('trigger_key', 'like', 'webhook:%'))
                ->groupBy('flow_id')->selectRaw('flow_id, MAX(started_at) AS last')->pluck('last', 'flow_id');
            foreach ($rows as $id => $last) {
                if (CarbonImmutable::parse((string) $last, 'UTC')->gt($quiet[$id])) {
                    unset($out[$id]);
                }
            }
        }

        return $out;
    }

    /** @return Health */
    private static function live(string $state, string $cause, string $message, string $label, string $path): array
    {
        return ['state' => $state, 'cause' => $cause, 'message' => $message, 'hint' => null, 'action' => ['label' => $label, 'path' => $path], 'since' => null, 'failing' => [], 'can_accept' => false];
    }
}
