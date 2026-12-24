<?php

declare(strict_types=1);

namespace App\Domain\Flows\Health;

use App\Analytics\Ch;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Listeners\RouteFlowTriggers;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Support\RunSubject;
use App\Domain\Flows\Support\TriggerQuote;
use App\Domain\Flows\Triggers\TriggerMatch;
use App\Domain\Segments\Models\Segment;
use App\Domain\Sites\Models\Site;
use App\Ingest\Pipeline\PiiSanitizer;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Por qué no entra nadie a una automatización (0.89.0, docs/diseno/se-mantiene-solo.md §3.2). Mira, en orden, lo que tendría que haber pasado
 * para que alguien entrara, y dice el primer punto en el que no quedó nadie: la web no manda datos, no ha llegado lo que la inicia, no se
 * sabe de quién es, llegó tarde, no cumple las condiciones o la persona ya había pasado.
 *
 * Cuando un evento no empieza nada no queda registro, y anotarlo haría más lento el camino de cada evento. Por eso se vuelven a evaluar los
 * últimos que llegaron (ClickHouse, hasta `SAMPLE`) con las mismas reglas que usa la entrada (`TriggerMatch`, `EnterFlow`): la causa no se
 * adivina, se comprueba. Las cifras son las de lo revisado y, si había más, lo dice (`more`). Un dato que no se guarda con el evento (una
 * respuesta del formulario) no se puede volver a comprobar, y también lo dice (`UNCHECKED`).
 */
final class FlowSilence
{
    /** Las causas, en el orden en que se miran. */
    public const SEGMENT_GONE = 'segment_gone';

    public const SITE = 'site';

    public const QUIET = 'quiet';

    public const NO_EVENTS = 'no_events';

    public const NO_CONTACT = 'no_contact';

    public const LATE = 'late';

    public const CONDITIONS = 'conditions';

    public const UNCHECKED = 'unchecked';

    public const REENTRY = 'reentry';

    public const EXCLUSION = 'exclusion';

    public const UNKNOWN = 'unknown';

    /** Cuántos de los últimos eventos se vuelven a evaluar. */
    public const SAMPLE = 300;

    /** Lo que acaba de llegar todavía puede estar en la cola: no cuenta como que no entró. */
    private const JUST_NOW_MINUTES = 15;

    /** Con algo de hoy, la web está mandando. */
    private const SITE_WORKS_HOURS = 24;

    /**
     * @param  string|null  $origin  de qué sitio venían los últimos en entrar (`origin()`)
     *
     * @throws \Throwable si no se pudieron leer los eventos: sin saberlo no se dice nada
     */
    public static function why(Flow $flow, CarbonImmutable $since, BusinessPulse $pulse, ?string $origin): HealthFinding
    {
        $type = (string) ($flow->trigger['type'] ?? '');
        if ($type === 'webhook') {
            // Lo que manda el otro sistema no pasa por los eventos: solo se sabe que no ha entrado nadie.
            return self::because(self::NO_EVENTS, ['webhook' => true]);
        }
        $event = (string) $flow->triggerEvent();
        $facts = ['event' => $event];
        if ($type === 'segment') {
            $segment = Segment::query()->find(PrefixedId::decode(Segment::ID_PREFIX, (string) ($flow->trigger['segment_id'] ?? '')) ?? '-');
            if ($segment === null) {
                return self::because(self::SEGMENT_GONE, $facts);
            }
            $facts['segment'] = ['id' => $segment->publicId(), 'name' => (string) $segment->name];
        }

        [$events, $total] = self::arrived($event, $since, $pulse, $type === 'segment' ? (string) $flow->trigger['segment_id'] : null);
        if ($type === 'event' && ($events === [] || $events[0]['at']->lt($pulse->now->subHours(self::SITE_WORKS_HOURS)))) {
            $trouble = $pulse->siteTrouble($event, $origin);
            if ($trouble !== null) {
                return self::site($trouble, $facts);
            }
        }
        if ($events === []) {
            $quiet = $type === 'segment' ? null : $pulse->quietSince();
            if ($quiet !== null) {
                return self::because(self::QUIET, $facts + ['quiet_since' => $quiet->toIso8601String()], 'quiet');
            }

            return self::because(self::NO_EVENTS, $facts + ($event === 'cart.abandoned' ? ['anonymous' => self::anonymousCarts($since, $pulse)] : []),
                $type === 'segment' ? null : TriggerKind::shared($event));
        }

        $facts['more'] = $total > count($events);
        $sanitizer = new PiiSanitizer;
        $filters = $flow->triggerFilters();
        $checked = array_filter($filters, fn ($f): bool => ! is_array($f) || $sanitizer->keeps($event, (string) ($f['prop'] ?? '')));
        $steps = [
            self::NO_CONTACT => fn (array $e): bool => $e['contact_id'] !== '',
            self::LATE => fn (array $e): bool => ! $e['late'],
            self::CONDITIONS => fn (array $e): bool => TriggerMatch::passes($checked, $e['props'], $flow->workspace_id, $e['site']),
        ];
        foreach ($steps as $cause => $passes) {
            $left = array_values(array_filter($events, $passes));
            if ($left === []) {
                return $cause === self::CONDITIONS
                    ? self::because($cause, $facts + ['count' => count($events), 'failing' => self::failing($flow, $checked, $events)])
                    : self::because($cause, $facts + ['count' => count($events)], TriggerKind::shared($event).':'.$cause);
            }
            $events = $left;
        }
        if (count($checked) < count($filters)) {
            return self::because(self::UNCHECKED, $facts + ['count' => count($events), 'failing' => array_keys(array_diff_key($filters, $checked))]);
        }

        return self::alreadyPassed($flow, $events, $facts);
    }

    /**
     * La web no manda datos. `key`: qué le pasa (`SiteHealth`), o `none` si no hay ninguna.
     *
     * @param  array{site: Site|null, key: string, since: CarbonImmutable|null, params: array<string, int|string>}  $trouble
     * @param  array<string, mixed>  $facts
     */
    public static function site(array $trouble, array $facts): HealthFinding
    {
        $site = $trouble['site'];

        return self::because(self::SITE, $facts + ['key' => $trouble['key']] + ($site !== null ? ['site' => $site->publicId(), 'host' => (string) $site->host] : [])
            + ($trouble['since'] !== null ? ['silent_since' => $trouble['since']->toIso8601String()] : []) + $trouble['params'], 'site:'.($site->id ?? 'none'));
    }

    /**
     * De dónde venían los últimos en entrar: el sitio, '' si no fue de un sitio (una página de aterrizaje, la API o el propio panel) o null
     * si nadie ha entrado.
     */
    public static function origin(Flow $flow): ?string
    {
        $run = FlowRun::query()->where('flow_id', $flow->id)->where('trigger_key', 'like', 'event:%')->orderByDesc('started_at')->first(['id', 'context']);

        return $run === null ? null : (string) $run->siteId();
    }

    /**
     * Cumplían, pero no podían entrar: ya la habían recibido, iban por ella o iban por otra que la excluye. Con las mismas reglas de
     * `EnterFlow`, según lo que pasaba en ese momento. Si con alguien no se explica, no se sabe la causa.
     *
     * @param  non-empty-list<array{at: CarbonImmutable, contact_id: string, site: string|null, props: array<string, mixed>, late: bool}>  $events
     * @param  array<string, mixed>  $facts
     */
    private static function alreadyPassed(Flow $flow, array $events, array $facts): HealthFinding
    {
        $event = (string) $flow->triggerEvent();
        $contacts = Contact::query()->whereKey(array_values(array_unique(array_column($events, 'contact_id'))))->get(['id', 'merged_into_id'])
            ->mapWithKeys(fn (Contact $c): array => [$c->id => (string) ($c->getAttribute('merged_into_id') ?? $c->id)])->all();
        // Quien ya se borró no cuenta.
        $events = array_values(array_filter($events, fn (array $e): bool => isset($contacts[$e['contact_id']])));
        if ($events === []) {
            return self::because(self::NO_EVENTS, $facts, TriggerKind::shared($event));
        }
        $people = array_values(array_unique(array_map(fn (array $e): string => $contacts[$e['contact_id']], $events)));
        $policy = (array) ($flow->reentry_policy ?? ['mode' => 'once']);
        $mode = (string) ($policy['mode'] ?? 'once');
        $days = max(1, (int) ($policy['days'] ?? 30));
        $exclusions = array_values(array_filter((array) ($flow->exclusions ?? []), 'is_string'));
        $runs = FlowRun::query()->whereIn('flow_id', [$flow->id, ...$exclusions])->whereIn('contact_id', $people)
            ->where(fn ($q) => $q->whereNull('trigger_key')->orWhere('trigger_key', 'not like', 'test:%'))
            ->where(fn ($q) => $q->whereNull('exit_reason')->orWhere('exit_reason', '!=', 'filter'))
            ->get(['id', 'flow_id', 'contact_id', 'status', 'started_at', 'ended_at', ...(RunSubject::about($event) ? ['context'] : [])])->groupBy('contact_id');
        $by = [self::REENTRY => [], self::EXCLUSION => []];
        $other = null;
        foreach ($events as $e) {
            $person = $contacts[$e['contact_id']];
            $subject = RunSubject::of($event, $e['props'], $e['site']);
            foreach ($runs->get($person, collect()) as $run) {
                if ($e['at']->lt($run->started_at)) {
                    continue;
                }
                $alive = $run->ended_at !== null ? $e['at']->lte($run->ended_at) : $run->isLive();
                if ($run->flow_id !== $flow->id) {
                    if ($alive) {
                        $by[self::EXCLUSION][$person] = true;
                        $other ??= $run->flow_id;

                        continue 2;
                    }
                } elseif (TriggerQuote::oneEach($flow, $subject) ? $subject?->is(RunSubject::ofRun($run)) === true
                    : ($mode === 'once' || ($mode === 'every_days' && $e['at']->subDays($days)->lte($run->started_at)) || ($alive && RunSubject::clash($subject, RunSubject::ofRun($run))))) {
                    $by[self::REENTRY][$person] = true;

                    continue 2;
                }
            }

            return self::because(self::UNKNOWN, $facts + ['count' => count($events), 'people' => count($people)]);
        }
        $cause = count($by[self::REENTRY]) >= count($by[self::EXCLUSION]) ? self::REENTRY : self::EXCLUSION;

        return self::because($cause, $facts + ['count' => count($events), 'people' => count($people)]
            + ($cause === self::EXCLUSION ? ['flow' => (string) Flow::query()->whereKey((string) $other)->value('name')] : ['mode' => $mode] + ($mode === 'every_days' ? ['days' => $days] : [])));
    }

    /**
     * Lo que llegó desde entonces de lo que la inicia: los últimos y cuántos fueron. Sin los importados ni los pedidos que pasaron por la
     * papelera, que nunca empiezan nada.
     *
     * @return array{0: list<array{at: CarbonImmutable, contact_id: string, site: string|null, props: array<string, mixed>, late: bool}>, 1: int}
     */
    private static function arrived(string $event, CarbonImmutable $since, BusinessPulse $pulse, ?string $segmentId): array
    {
        $where = "workspace_id = {workspace_id:UInt32} AND event = {event:String} AND occurred_at > {since:DateTime64(3)} AND occurred_at <= {until:DateTime64(3)} AND source_type != 'import'"
            .($segmentId !== null ? ' AND toString(properties.segment_id) = {segment:String}' : '')
            .($event === 'order.status_changed' ? " AND toString(properties.to) != 'trash' AND toString(properties.from) != 'trash'" : '');
        $params = ['event' => $event, 'since' => $since->utc()->format('Y-m-d H:i:s.v'), 'until' => $pulse->now->subMinutes(self::JUST_NOW_MINUTES)->utc()->format('Y-m-d H:i:s.v')]
            + ($segmentId !== null ? ['segment' => $segmentId] : []);
        $rows = Ch::forWorkspace($pulse->workspace)->select(
            "SELECT toString(occurred_at) AS at, toString(received_at) AS received, source_type, contact_id, site_id, toJSONString(properties) AS props
             FROM events WHERE $where ORDER BY occurred_at DESC LIMIT 1 BY event_id LIMIT ".self::SAMPLE, $params);
        if ($rows === []) {
            return [[], 0];
        }
        $total = count($rows) < self::SAMPLE ? count($rows) : (int) Ch::forWorkspace($pulse->workspace)->value("SELECT uniqExact(event_id) FROM events WHERE $where", $params);
        $sites = $pulse->sites()->pluck('id', 'ch_id')->all();
        $out = [];
        foreach ($rows as $row) {
            $at = CarbonImmutable::parse((string) $row['at'], 'UTC');
            $props = json_decode((string) $row['props'], true);
            $out[] = [
                'at' => $at,
                'contact_id' => (string) $row['contact_id'],
                'site' => isset($sites[(int) $row['site_id']]) ? (string) $sites[(int) $row['site_id']] : null,
                'props' => is_array($props) ? $props : [],
                // Como `EventIngested::lateBy`: la tienda lo mandó días después de que pasó.
                'late' => in_array($row['source_type'], ['server', 'browser'], true)
                    && $at->diffInHours(CarbonImmutable::parse((string) $row['received'], 'UTC')) > RouteFlowTriggers::MAX_LATE_HOURS,
            ];
        }

        return [$out, $total];
    }

    /**
     * Las condiciones que ninguno cumple, por su lugar en la lista. Vacía: cada una la cumple alguno, pero ninguno las cumple todas.
     *
     * @param  array<int, mixed>  $filters
     * @param  list<array{at: CarbonImmutable, contact_id: string, site: string|null, props: array<string, mixed>, late: bool}>  $events
     * @return list<int>
     */
    private static function failing(Flow $flow, array $filters, array $events): array
    {
        $out = [];
        foreach ($filters as $i => $filter) {
            foreach ($events as $event) {
                if (TriggerMatch::passes([$filter], $event['props'], $flow->workspace_id, $event['site'])) {
                    continue 2;
                }
            }
            $out[] = $i;
        }

        return $out;
    }

    /** Carritos quietos sin comprar de quienes no dejaron su correo ni su WhatsApp: existen, pero no se sabe a quién escribirle. */
    private static function anonymousCarts(CarbonImmutable $since, BusinessPulse $pulse): int
    {
        return DB::table('carts')->where('workspace_id', $pulse->workspace->id)->whereIn('status', ['active', 'abandoned', 'expired'])
            ->whereBetween('last_activity_at', [$since->utc(), $pulse->now->subHours(3)->utc()])->whereNull('contact_id')->where('items_count', '>', 0)->count();
    }

    /** @param  array<string, mixed>  $facts */
    private static function because(string $cause, array $facts, ?string $shared = null): HealthFinding
    {
        return new HealthFinding(FlowHealth::STOPPED, $cause, $facts, $shared);
    }
}
