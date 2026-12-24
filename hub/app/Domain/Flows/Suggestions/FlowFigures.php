<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions;

use App\Domain\Flows\Support\PurchaseSinceTrigger;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Las cifras con las que se piensa una mejora (0.89.0): solo de la versión que está enviando, sin las pruebas ni el grupo de control, con los
 * mismos criterios de `FlowAnalytics`. Las de todas las automatizaciones salen en dos consultas; las demás, solo si una regla las necesita.
 * Cada mensaje se sabe de qué paso es por su clave (`run:{recorrido}:{paso}:{intento}`, `RunState::idempotencyKey`).
 */
final class FlowFigures
{
    /** Las personas se cuentan en el último mes. */
    public const DAYS = 30;

    /** Los mensajes de un paso, en el último medio año: los de una automatización tranquila tardan en juntarse. */
    private const MESSAGE_DAYS = 180;

    /** Un mensaje cuenta cuando ya pasó una semana para que lo abran, respondan o compren. */
    private const SETTLED_DAYS = 7;

    /** Sin respuesta en este tiempo, nadie contestó. */
    public const ANSWER_HOURS = 24;

    /** El recorrido y el paso de un mensaje, de su clave. */
    public const RUN = "SUBSTRING_INDEX(SUBSTRING_INDEX(m.idempotency_key, ':', 2), ':', -1)";

    public const NODE = "SUBSTRING_INDEX(SUBSTRING_INDEX(m.idempotency_key, ':', 3), ':', -1)";

    private const SENT_AT = 'COALESCE(m.sent_at, m.created_at)';

    /** @var array<string, int>|null */
    private ?array $entered = null;

    /** @var array<string, array<string, array{sent: int, opened: int, clicked: int, replied: int, won: int}>>|null */
    private ?array $messages = null;

    private ?bool $opens = null;

    /** @param  array<string, string>  $versions  la versión que envía cada una, por automatización */
    public function __construct(private readonly Workspace $workspace, private readonly array $versions, private readonly CarbonImmutable $now) {}

    /** Personas que entraron en los últimos 30 días. */
    public function entered(string $flowId): int
    {
        $this->entered ??= $this->runs(array_keys($this->versions), array_values($this->versions))
            ->groupBy('r.flow_id')->selectRaw('r.flow_id, COUNT(DISTINCT r.contact_id) AS n')->pluck('n', 'flow_id')->map(fn (mixed $n): int => (int) $n)->all();

        return $this->entered[$flowId] ?? 0;
    }

    /**
     * Cómo le ha ido al mensaje de un paso: `won`, cuántas de esas personas lograron la meta después de recibirlo.
     *
     * @return array{sent: int, opened: int, clicked: int, replied: int, won: int}
     */
    public function message(string $flowId, string $nodeId): array
    {
        if ($this->messages === null) {
            $this->messages = [];
            $rows = $this->sent(array_keys($this->versions), array_values($this->versions), $this->now->subDays(self::MESSAGE_DAYS), $this->now->subDays(self::SETTLED_DAYS))
                ->selectRaw('m.flow_id, '.self::NODE.' AS node, COUNT(*) AS sent, SUM(m.opened_at IS NOT NULL OR m.clicked_at IS NOT NULL) AS opened, SUM(m.clicked_at IS NOT NULL) AS clicked,
                    SUM(m.replied_at IS NOT NULL) AS replied, SUM(r.exit_reason = \'goal_reached\' AND r.ended_at >= '.self::SENT_AT.') AS won')
                ->groupBy('m.flow_id', 'node')->get();
            foreach ($rows as $row) {
                $this->messages[(string) $row->flow_id][(string) $row->node] = ['sent' => (int) $row->sent, 'opened' => (int) $row->opened, 'clicked' => (int) $row->clicked, 'replied' => (int) $row->replied, 'won' => (int) $row->won];
            }
        }

        return $this->messages[$flowId][$nodeId] ?? ['sent' => 0, 'opened' => 0, 'clicked' => 0, 'replied' => 0, 'won' => 0];
    }

    /**
     * Personas que recibieron alguno de esos mensajes en los últimos 30 días, hace más de un día, por país; `missed`, las que desde que entraron
     * no han logrado la meta ni comprado. Un pedido contraentrega o por pagar es una compra (`PurchaseSinceTrigger`), aunque la meta
     * «pedido pagado» no lo cuente hasta que lo entreguen.
     *
     * @param  list<string>  $nodeIds
     * @return array{people: int, missed: int, countries: array<string, int>} `countries`: las de `missed`
     */
    public function received(string $flowId, array $nodeIds): array
    {
        $people = $this->sent([$flowId], [$this->versions[$flowId] ?? ''], $this->now->subDays(self::DAYS), $this->now->subDay())
            ->leftJoin('contacts as c', 'c.id', '=', 'm.contact_id')->whereIn(DB::raw(self::NODE), $nodeIds)
            ->selectRaw("m.contact_id, UPPER(COALESCE(NULLIF(MAX(c.country), ''), ?)) AS to_country, MAX(COALESCE(r.exit_reason, '') = 'goal_reached') AS won, MIN(r.started_at) AS entered", [$this->country()])
            ->groupBy('m.contact_id');
        $not = implode(', ', array_fill(0, count(PurchaseSinceTrigger::NOT_A_PURCHASE), '?'));
        $rows = DB::query()->fromSub($people, 'p')->selectRaw("to_country, COUNT(*) AS people, SUM(won = 0 AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.workspace_id = ? AND o.contact_id = p.contact_id
            AND o.status NOT IN ({$not}) AND (o.created_at >= p.entered OR o.paid_at >= p.entered))) AS missed", [$this->workspace->id, ...PurchaseSinceTrigger::NOT_A_PURCHASE])
            ->groupBy('to_country')->get();
        $countries = [];
        foreach ($rows as $row) {
            $countries[(string) $row->to_country] = (int) $row->missed;
        }

        return ['people' => (int) $rows->sum('people'), 'missed' => array_sum($countries), 'countries' => array_filter($countries)];
    }

    /**
     * ¿Alguien que recibió alguno de esos mensajes hizo un pedido en la semana siguiente? También los que se pagan al recibirlos, que la meta
     * todavía no cuenta.
     *
     * @param  list<string>  $nodeIds
     */
    public function orderedAfter(string $flowId, array $nodeIds): bool
    {
        return $this->sent([$flowId], [$this->versions[$flowId] ?? ''], $this->now->subDays(self::MESSAGE_DAYS), $this->now->subDays(self::SETTLED_DAYS))->whereIn(DB::raw(self::NODE), $nodeIds)
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('orders as o')->whereColumn('o.workspace_id', 'm.workspace_id')->whereColumn('o.contact_id', 'm.contact_id')
                ->whereNotIn('o.status', PurchaseSinceTrigger::NOT_A_PURCHASE)->whereRaw('o.created_at BETWEEN '.self::SENT_AT.' AND '.self::SENT_AT.' + INTERVAL '.self::SETTLED_DAYS.' DAY'))->exists();
    }

    /**
     * De las personas que entraron en los últimos 30 días, las que aceptaron que les escriban por WhatsApp, por país.
     *
     * @return array<string, int>
     */
    public function acceptWhatsapp(string $flowId): array
    {
        return $this->runs([$flowId], [$this->versions[$flowId] ?? ''])->join('contacts as c', 'c.id', '=', 'r.contact_id')->whereNotNull('c.phone_bidx')
            ->join('contact_consents as cc', fn ($join) => $join->on('cc.contact_id', '=', 'r.contact_id')->on('cc.workspace_id', '=', 'r.workspace_id'))
            ->where('cc.channel', 'whatsapp')->where('cc.purpose', 'marketing')->where('cc.status', 'granted')
            ->selectRaw("UPPER(COALESCE(NULLIF(c.country, ''), ?)) AS to_country, COUNT(DISTINCT r.contact_id) AS people", [$this->country()])
            ->groupBy('to_country')->pluck('people', 'to_country')->map(fn (mixed $n): int => (int) $n)->all();
    }

    /**
     * Personas que respondieron un mensaje de esa automatización en los últimos 30 días y no recibieron ni una palabra en el día siguiente, ni
     * del equipo, ni de la IA, ni de otra automatización que contesta. Quien respondió para darse de baja no cuenta: no esperaba respuesta.
     */
    public function leftWaiting(string $flowId): int
    {
        return $this->sent([$flowId], [$this->versions[$flowId] ?? ''], $this->now->subDays(self::DAYS), $this->now)->where('m.channel', 'whatsapp')
            ->whereNotNull('m.replied_at')->where('m.replied_at', '<=', $this->now->subHours(self::ANSWER_HOURS)->utc())
            ->whereNotExists(self::answered(...))->whereNotExists(self::left(...))->distinct()->count('m.contact_id');
    }

    /** El equipo, la IA u otro mensaje que no es de promoción le escribió en el día siguiente a su respuesta. */
    public static function answered(Builder $query): void
    {
        $query->selectRaw('1')->from('messages as a')->whereColumn('a.workspace_id', 'm.workspace_id')->whereColumn('a.contact_id', 'm.contact_id')
            ->where('a.direction', 'out')->where(fn (Builder $w) => $w->whereNotIn('a.source_type', ['flow', 'campaign'])->orWhere('a.kind', '!=', 'marketing'))->whereColumn('a.created_at', '>=', 'm.replied_at')
            ->whereRaw('a.created_at <= m.replied_at + INTERVAL '.self::ANSWER_HOURS.' HOUR');
    }

    /** Respondió para que no le escriban más. */
    public static function left(Builder $query): void
    {
        $query->selectRaw('1')->from('contact_consents as cc')->whereColumn('cc.contact_id', 'm.contact_id')->whereColumn('cc.workspace_id', 'm.workspace_id')
            ->where('cc.channel', 'whatsapp')->where('cc.status', 'revoked')->whereRaw('cc.revoked_at >= m.replied_at - INTERVAL 5 MINUTE');
    }

    /** ¿Su correo dice cuándo lo abren? Sin ninguna apertura en tres meses, no se puede decir que nadie abre. */
    public function tracksOpens(): bool
    {
        return $this->opens ??= DB::table('messages')->where('workspace_id', $this->workspace->id)->where('direction', 'out')->where('created_at', '>=', $this->now->subDays(90)->utc())
            ->where('channel', 'email')->whereNotNull('opened_at')->exists();
    }

    /**
     * @param  list<string>  $flowIds
     * @param  list<string>  $versionIds
     */
    private function runs(array $flowIds, array $versionIds): Builder
    {
        return self::real(DB::table('flow_runs as r'))->where('r.workspace_id', $this->workspace->id)->whereIn('r.flow_id', $flowIds)->whereIn('r.flow_version_id', $versionIds)
            ->where('r.started_at', '>=', $this->now->subDays(self::DAYS)->utc());
    }

    /**
     * Los mensajes que salieron de esas automatizaciones entre esas fechas.
     *
     * @param  list<string>  $flowIds
     * @param  list<string>  $versionIds
     */
    private function sent(array $flowIds, array $versionIds, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return self::real(DB::table('messages as m')->join('flow_runs as r', 'r.id', '=', DB::raw(self::RUN)))
            ->where('m.workspace_id', $this->workspace->id)->whereIn('m.flow_id', $flowIds)->whereBetween('m.created_at', [$from->utc(), $to->utc()])->where('m.direction', 'out')
            ->where(fn (Builder $q) => $q->whereNotNull('m.sent_at')->orWhereIn('m.status', ['sent', 'delivered', 'read']))
            ->where('r.workspace_id', $this->workspace->id)->whereIn('r.flow_version_id', $versionIds);
    }

    /** Sin las pruebas ni el grupo de control, que no recibe nada. */
    public static function real(Builder $query): Builder
    {
        return $query->where('r.is_holdout', false)->where(fn (Builder $q) => $q->whereNull('r.trigger_key')->orWhere('r.trigger_key', 'not like', 'test:%'));
    }

    private function country(): string
    {
        return strtoupper((string) ($this->workspace->country ?: 'CO'));
    }
}
