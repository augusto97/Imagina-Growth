<?php

declare(strict_types=1);

namespace App\Domain\Reports\Queries;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Home\Queries\HomeConversations;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentPerformance;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Messaging\Coexistence\BusinessAppMessages;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lo de los chats en un periodo, para los informes (0.29.0, R3: el semanal, el reporte mensual y el de la agencia): lo
 * vendido desde conversaciones (la IA, el equipo y los negocios cerrados por chat), los chats con mensajes del cliente,
 * los que atendió la IA y los que resolvió sola, y el tiempo que ahorró. Es **la** misma cifra del Inicio: el dinero de
 * `MoneyGenerated::fromConversations`, los chats de `AgentPerformance::conversations` y el tiempo con lo que tarda de
 * verdad el equipo en responder (`HomeConversations::timeSaved`, 0.33.0, R10); no se recalcula aquí. Sin datos personales: todo son conteos y sumas.
 */
final class ChatResults
{
    public function __construct(
        private readonly MoneyGenerated $money,
        private readonly AgentPerformance $performance,
        private readonly CurrentWorkspace $current,
    ) {}

    /**
     * @return array{vendido: float, vendido_por_la_ia: float, vendido_por_el_equipo: float, negocios_cerrados_por_chat: float,
     *     ventas: int, chats: int, atendidos_por_la_ia: int, resueltos_por_la_ia: int, respuestas_de_la_ia: int,
     *     minutos_ahorrados: int, horas_ahorradas: float}
     */
    public function figures(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $sales = $this->money->fromConversations($workspace, $from, $to);
        $ai = $this->current->run($workspace, fn (): array => $this->performance->counts($from, $to));
        $minutes = HomeConversations::timeSaved($workspace->id, (int) $ai['replies'])['minutes'];

        return [
            'vendido' => self::round($sales['total']),
            'vendido_por_la_ia' => self::round($sales['ai']['revenue']),
            'vendido_por_el_equipo' => self::round($sales['team']['revenue']),
            'negocios_cerrados_por_chat' => self::round($sales['leads']['revenue']),
            'ventas' => (int) $sales['orders'],
            'chats' => self::chats($workspace, $from, $to),
            'atendidos_por_la_ia' => $ai['attended'],
            'resueltos_por_la_ia' => $ai['alone'],
            'respuestas_de_la_ia' => (int) $ai['replies'],
            'minutos_ahorrados' => $minutes,
            'horas_ahorradas' => round($minutes / 60, 1),
        ];
    }

    /**
     * Quién logró lo vendido por los chats, solo las partes que hay (0.95.0): la IA, el equipo y los clientes ganados por un chat.
     *
     * @param  array<string, mixed>  $figures  las de `figures`
     * @return list<array{key: string, who: string, amount: float}>
     */
    public static function parts(array $figures): array
    {
        $parts = [];
        foreach (['vendido_por_la_ia' => __('La IA'), 'vendido_por_el_equipo' => __('Tu equipo'), 'negocios_cerrados_por_chat' => __('Clientes ganados')] as $key => $who) {
            if ((float) ($figures[$key] ?? 0) > 0) {
                $parts[] = ['key' => $key, 'who' => (string) $who, 'amount' => (float) $figures[$key]];
            }
        }

        return $parts;
    }

    /**
     * El periodo y el anterior, con el cambio de lo vendido. Null si en los dos no hubo chats, atención de la IA ni
     * ventas por chat: una tienda sin chats recibe su informe de siempre, sin bloques vacíos.
     *
     * @return array{actual: array<string, int|float>, anterior: array<string, int|float>, cambio_vendido_pct: float|null}|null
     */
    public function compare(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $prevFrom, CarbonImmutable $prevTo): ?array
    {
        $now = $this->figures($workspace, $from, $to);
        $before = $this->figures($workspace, $prevFrom, $prevTo);
        if (self::isEmpty($now) && self::isEmpty($before)) {
            return null;
        }

        return [
            'actual' => $now,
            'anterior' => $before,
            'cambio_vendido_pct' => $before['vendido'] > 0 ? round(($now['vendido'] - $before['vendido']) / $before['vendido'] * 100, 1) : null,
        ];
    }

    /** @param array<string, int|float> $figures */
    public static function isEmpty(array $figures): bool
    {
        return (int) $figures['chats'] === 0 && (int) $figures['atendidos_por_la_ia'] === 0 && (float) $figures['vendido'] <= 0.0;
    }

    /** «2 h 15 min», «45 min»: el tiempo ahorrado en palabras (correo y PDF). */
    public static function duration(int $minutes): string
    {
        if ($minutes < 60) {
            return __(':m min', ['m' => Money::number($minutes)]);
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return $m === 0 ? __(':h h', ['h' => Money::number($h)]) : __(':h h :m min', ['h' => Money::number($h), 'm' => $m]);
    }

    /** Los chats con al menos un mensaje del cliente en el periodo (sin el historial importado de la app de WhatsApp). */
    private static function chats(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): int
    {
        return self::customerMessages($workspace, $from, $to)->distinct()->count('conversation_id');
    }

    /**
     * **Los** mensajes del cliente que hacen un chat del periodo (entrantes con conversación, sin el historial ni los ecos
     * de la app de WhatsApp): la base de `chats` aquí y de la métrica `chats` de «Pregúntale a tus datos» (0.29.0, R8).
     */
    public static function customerMessages(Workspace|string $workspace, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        $id = $workspace instanceof Workspace ? $workspace->id : $workspace;

        return self::customerMessage(DB::table('messages')->where('workspace_id', $id), 'messages')
            ->where('created_at', '>=', $from->utc())->where('created_at', '<', $to->utc());
    }

    /**
     * La regla de «mensaje del cliente» sobre una consulta de `messages` con alias (también la usan los grupos según los
     * chats, 0.32.0 K5): entrante, con conversación y sin el historial ni los ecos de la app de WhatsApp.
     */
    public static function customerMessage(Builder $query, string $alias): Builder
    {
        return $query->where($alias.'.direction', 'in')->whereNotNull($alias.'.conversation_id')
            ->where(fn ($q) => $q->whereNull($alias.'.source_type')->orWhereNotIn($alias.'.source_type', BusinessAppMessages::SOURCES));
    }

    private static function round(string $amount): float
    {
        return round((float) $amount, 0);
    }
}
