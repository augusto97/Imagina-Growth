<?php

declare(strict_types=1);

namespace App\Domain\Flows\Health;

use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowHealthCheck;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Says\FlowPhrases;
use App\Domain\Flows\Watches\WatchRule;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Revisa las automatizaciones activas de un negocio y guarda cómo está cada una en `flow_health` (0.89.0, docs/diseno/se-mantiene-solo.md
 * §3.2). Corre una vez al día (`igr:flows:health`), al abrir la lista si lo guardado tiene más de diez minutos y cuando vuelve a entrar
 * alguien a una que había parado. Siempre en la cola y con el negocio activo (`ReviewFlowHealthJob`).
 *
 * **Dejó de correr** solo si nada más lo explica. No se mira la que tiene menos de 14 días encendida ni la que empieza por una fecha, por un
 * dato del cliente o a mano: ahí que nadie entre es normal. Con las demás:
 *
 * - su ritmo de los últimos 60 días tiene que romperse (`FlowRhythm`), sin contar los días cerrados; y si depende de lo que hace el equipo
 *   (marcar una cita, despachar), al menos una semana, sin contar tampoco fin de año ni Semana Santa;
 * - si todo el negocio está quieto y su web sí responde, también una semana: casi siempre es que cerró unos días;
 * - si hace un año paró por las mismas fechas, es de temporada; y si alguien dijo «Es normal», no se insiste hasta que vuelva a entrar alguien.
 *
 * Si es la web o el negocio entero, quedan marcadas todas las que dependen de eso, con la misma causa y un solo aviso.
 */
final class ReviewFlowHealth
{
    private const TASK = 'flows.health';

    public const MIN_ACTIVE_DAYS = 14;

    /** Lo mínimo sin nadie cuando depende del equipo o cuando todo el negocio está quieto. */
    private const WEEK_HOURS = 168;

    /** Recién encendida todavía no se dice nada de lo que ha llegado. */
    private const NEW_HOURS = 48;

    /** Cuántas entradas se leen para conocer el ritmo. */
    private const MAX_ENTRIES = 20_000;

    /** La pausa de este año puede durar un poco más que la del año pasado. */
    private const SEASON_MARGIN_DAYS = 14;

    public function __construct(private readonly FlowHealthNotices $notices) {}

    public function handle(Workspace $workspace, ?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();
        $flows = Flow::query()->where('status', Flow::ACTIVE)->whereNotNull('current_version_id')->orderBy('id')->get();
        FlowHealthCheck::query()->whereNotIn('flow_id', $flows->modelKeys())->delete();
        $before = FlowHealthCheck::query()->get()->keyBy('flow_id');
        $pulse = new BusinessPulse($workspace, $now);
        /** @var array<string, CarbonImmutable|null> $last */
        $last = [];
        /** @var array<string, HealthFinding> $found */
        $found = [];
        KeepGoing::each(self::TASK, $flows, function (Flow $flow) use ($pulse, $before, &$last, &$found): void {
            $last[$flow->id] = self::lastEntry($flow);
            $found[$flow->id] = $this->look($flow, $last[$flow->id], $pulse, $before->get($flow->id));
        }, fn (Flow $flow) => ['workspace' => $workspace->id, 'flow' => $flow->id]);

        foreach ($flows as $flow) {
            $result = isset($found[$flow->id]) ? self::withTheBusiness($flow, $found[$flow->id], $last[$flow->id] ?? null, $found, $pulse) : null;
            if ($result === null) {
                continue; // no se pudo leer algo: queda lo que había
            }
            $row = $before->get($flow->id) ?? new FlowHealthCheck(['flow_id' => $flow->id, 'workspace_id' => $workspace->id]);
            $still = $result->state === FlowHealth::STOPPED && $row->state === FlowHealth::STOPPED;
            $open = self::openSince($flow);
            $at = $last[$flow->id] ?? null;
            $facts = $result->facts + ($result->cause !== null ? ['web' => $pulse->web()] : []) + ($at === null ? ['never' => true] : ['last' => $at->toIso8601String()]);
            $row->fill(['state' => $result->state, 'cause' => $result->cause, 'facts' => $facts, 'shared_key' => $result->shared, 'alarm' => $result->alarm,
                'since' => ($at ?? $open)->max($open), 'checked_at' => $now] + ($still ? [] : ['noticed_at' => null, 'notice_id' => null]))->save();
        }
        $this->notices->handle($workspace, $now);
    }

    private function look(Flow $flow, ?CarbonImmutable $last, BusinessPulse $pulse, ?FlowHealthCheck $before): HealthFinding
    {
        $now = $pulse->now;
        $type = (string) ($flow->trigger['type'] ?? '');
        $recent = $last !== null && $last->gte($now->subDays(FlowHealth::RECENT_DAYS));
        $state = $recent ? FlowHealth::WORKING : FlowHealth::WAITING;
        $open = self::openSince($flow);

        if (in_array($type, ['event', 'segment', 'webhook'], true)) {
            $stopped = $last !== null ? $this->stopped($flow, $last, $open, $pulse, $before) : null;
            if ($stopped instanceof HealthFinding) {
                return $stopped;
            }
            $event = (string) $flow->triggerEvent();
            if ($type === 'event' && ($last === null || $last->lte($now->subDay())) && $pulse->someSiteIsDown($event)) {
                // La web no manda nada desde hace un día o más: no hace falta esperar a que se rompa el ritmo para decirlo. El aviso sí espera.
                $trouble = $pulse->siteTrouble($event, FlowSilence::origin($flow), visits: false);
                if ($trouble !== null) {
                    return FlowSilence::site($trouble, ['event' => $event])->as($last !== null ? FlowHealth::STOPPED : FlowHealth::WAITING);
                }
            }
            if ($last === null && $type !== 'webhook' && $open->lte($now->subHours(self::NEW_HOURS))) {
                // Nadie ha entrado nunca: si llega lo que la inicia y nadie pasa, se dice por qué. Si no ha llegado nada, solo espera.
                $why = FlowSilence::why($flow, $open, $pulse, null);

                return in_array($why->cause, [FlowSilence::NO_EVENTS, FlowSilence::QUIET], true) && ($why->facts['anonymous'] ?? 0) === 0
                    ? new HealthFinding($state, null, array_intersect_key($why->facts, ['segment' => 1])) : $why->as($state);
            }

            return $stopped !== null ? new HealthFinding($state, null, [$stopped => true]) : $this->delivery($flow, $recent, $state, $now);
        }
        if ($type === 'date' && ! $recent) {
            return new HealthFinding($state, null, NextDate::facts($flow, $pulse));
        }

        return $this->delivery($flow, $recent, $state, $now);
    }

    private function delivery(Flow $flow, bool $recent, string $state, CarbonImmutable $now): HealthFinding
    {
        return ($recent ? FlowDelivery::trouble($flow, $now) : null) ?? new HealthFinding($state);
    }

    /**
     * Si dejó de correr, lo que hay que guardar; si paró pero es normal, por qué (`season` o `normal`); null si va a su ritmo.
     */
    private function stopped(Flow $flow, CarbonImmutable $last, CarbonImmutable $open, BusinessPulse $pulse, ?FlowHealthCheck $before): HealthFinding|string|null
    {
        $now = $pulse->now;
        if ($last->gt($now->subHours(FlowRhythm::MIN_SILENCE_HOURS)) || $open->gt($now->subHours(FlowRhythm::MIN_SILENCE_HOURS)) || self::resumed($flow)->gt($now->subDays(self::MIN_ACTIVE_DAYS))) {
            return null;
        }
        $rhythm = self::rhythm($flow, $last, $pulse);
        if ($rhythm === null) {
            return null;
        }
        $event = (string) $flow->triggerEvent();
        // Lo que manda otro sistema no se conoce: se espera lo mismo que con lo que hace el equipo.
        $slow = $event === '' || TriggerKind::byTeam($event);
        $broke = fn (bool $slow): bool => $rhythm->broke($now->getTimestamp(), $pulse->closedSince($last->max($open), $slow), $open->getTimestamp(), $slow ? self::WEEK_HOURS : FlowRhythm::MIN_SILENCE_HOURS);
        if (! $broke($slow)) {
            return null;
        }
        $origin = FlowSilence::origin($flow);
        if (! $slow && $pulse->siteTrouble($event, $origin) === null && $pulse->quietSince() !== null && ! $broke(true)) {
            return null;
        }
        if (self::pausedLastYear($flow, $last, $rhythm, $now)) {
            return 'season';
        }
        if ($before?->normal_since !== null && $last->lte($before->normal_since)) {
            return 'normal';
        }
        $why = FlowSilence::why($flow, $last->max($open), $pulse, $origin);
        if ($why->cause === FlowSilence::UNKNOWN) {
            // Cumplía todo y nadie entró: es nuestro. Queda en el registro para buscarlo.
            Log::warning('igr.flows.silence_unknown', ['workspace' => $flow->workspace_id, 'flow' => $flow->id, 'event' => $event]);
        }

        return $why->as(FlowHealth::STOPPED, alarm: true);
    }

    /**
     * Si no pasa nada en todo el negocio, tampoco va a entrar nadie en las demás, aunque su ritmo todavía no lo diga: quedan con la misma
     * causa. Así el aviso cuenta todas y no llega otro cada vez que se rompe el ritmo de una.
     *
     * @param  array<string, HealthFinding>  $found
     */
    private static function withTheBusiness(Flow $flow, HealthFinding $mine, ?CarbonImmutable $last, array $found, BusinessPulse $pulse): HealthFinding
    {
        if ($mine->state === FlowHealth::STOPPED || $last === null || ($flow->trigger['type'] ?? null) !== 'event') {
            return $mine;
        }
        foreach ($found as $other) {
            $quiet = $other->alarm && $other->cause === FlowSilence::QUIET ? $pulse->quietSince() : null;
            if ($quiet !== null && $last->lte($quiet->addHour())) {
                return new HealthFinding(FlowHealth::STOPPED, FlowSilence::QUIET, ['event' => (string) $flow->triggerEvent()] + $other->facts, $other->shared);
            }
        }

        return $mine;
    }

    private static function rhythm(Flow $flow, CarbonImmutable $last, BusinessPulse $pulse): ?FlowRhythm
    {
        $from = $last->subDays(FlowRhythm::WINDOW_DAYS)->max(self::sameTriggerSince($flow));
        $rows = self::entries($flow)->where('started_at', '>=', $from->utc())->where('started_at', '<=', $last->utc())->orderByDesc('started_at')->limit(self::MAX_ENTRIES)->get(['started_at', 'contact_id']);
        $entries = [];
        foreach ($rows as $row) {
            $entries[] = CarbonImmutable::parse((string) $row->started_at, 'UTC')->getTimestamp();
        }
        if ($entries === []) {
            return null;
        }
        // El hueco hasta la primera de esos 60 días también cuenta: desde la entrada anterior o desde que se encendió.
        $previous = self::entries($flow)->where('started_at', '<', $from->utc())->max('started_at');
        $since = is_string($previous) && $from->eq($last->subDays(FlowRhythm::WINDOW_DAYS)) ? CarbonImmutable::parse($previous, 'UTC') : $from;

        return FlowRhythm::of(array_reverse($entries), $rows->unique('contact_id')->count(), $since->getTimestamp(), $pulse->timezone(), ($flow->trigger['type'] ?? null) !== 'segment');
    }

    /** ¿Hace un año, por esta misma fecha, también llevaba demasiado sin nadie? Entonces es de temporada, mientras no dure mucho más. */
    private static function pausedLastYear(Flow $flow, CarbonImmutable $last, FlowRhythm $rhythm, CarbonImmutable $now): bool
    {
        $then = $now->subYear();
        $before = self::entries($flow)->whereBetween('started_at', [$then->subDays(120)->utc(), $then->utc()])->max('started_at');
        $after = is_string($before) ? self::entries($flow)->where('started_at', '>', $then->utc())->min('started_at') : null;
        if (! is_string($before) || ! is_string($after)) {
            return false;
        }
        $pause = CarbonImmutable::parse($after, 'UTC')->getTimestamp() - CarbonImmutable::parse($before, 'UTC')->getTimestamp();

        return $rhythm->broke($last->getTimestamp() + $pause) && $now->getTimestamp() - $last->getTimestamp() <= $pause + self::SEASON_MARGIN_DAYS * 86_400;
    }

    /** Las entradas de verdad, por lo que la inicia: sin las pruebas ni las que alguien agregó a mano. */
    private static function entries(Flow $flow): Builder
    {
        return DB::table('flow_runs')->where('workspace_id', $flow->workspace_id)->where('flow_id', $flow->id)->where('trigger_key', 'like', match ($flow->trigger['type'] ?? null) {
            'webhook' => 'webhook:%', 'date' => 'date:%', 'threshold' => 'threshold:%', 'manual' => 'manual:%', WatchRule::TYPE => 'watch:%', FlowPhrases::TYPE => 'says:%',
            default => 'event:%',
        });
    }

    private static function lastEntry(Flow $flow): ?CarbonImmutable
    {
        $at = self::entries($flow)->orderByDesc('started_at')->value('started_at');

        return is_string($at) ? CarbonImmutable::parse($at, 'UTC') : null;
    }

    /** Desde cuándo podía entrar alguien con lo que está publicado: se encendió o se publicó otra versión. */
    private static function openSince(Flow $flow): CarbonImmutable
    {
        $published = $flow->currentVersion()?->published_at;

        return $published !== null ? self::resumed($flow)->max(CarbonImmutable::instance($published)) : self::resumed($flow);
    }

    private static function resumed(Flow $flow): CarbonImmutable
    {
        return CarbonImmutable::instance($flow->resumed_at ?? $flow->activated_at ?? $flow->created_at ?? now());
    }

    /** Desde cuándo empieza con lo mismo: lo que entraba con otro disparador no dice nada del ritmo de este. */
    private static function sameTriggerSince(Flow $flow): CarbonImmutable
    {
        $since = CarbonImmutable::createFromTimestamp(0);
        $versions = FlowVersion::query()->where('flow_id', $flow->id)->whereNotNull('published_at')->orderByDesc('version')->limit(20)->get(['id', 'settings', 'published_at']);
        foreach ($versions as $i => $version) {
            $older = $versions->get($i + 1)->settings['trigger'] ?? null;
            if ($older !== null && $older != ($version->settings['trigger'] ?? $flow->trigger)) {
                return CarbonImmutable::instance($version->published_at ?? $since);
            }
        }

        return $since;
    }
}
