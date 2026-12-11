<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Queries;

use App\Analytics\Semantic\MetricQueryRunner;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Messaging\Coexistence\BusinessAppMessages;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Quiénes respondieron a una campaña o a una automatización y cuánto se vendió después en el chat (0.28.0, revisión de
 * módulos M6; modulos.md M09 y M10): «respondieron 84 → 12 ventas en el chat».
 *
 * - **Respondieron:** personas con un mensaje entrante en su conversación (el mismo contacto y la misma cuenta del
 *   canal) después de que salió un mensaje de la fuente y dentro de la ventana de atribución
 *   (`MoneyGenerated::clickDays`). No cuenta lo que trae la app de WhatsApp Business ni el historial importado.
 * - **Ventas en el chat:** las ventas desde conversaciones de `MoneyGenerated` (las que cerró la IA o el equipo en el
 *   chat, con la misma regla de una sola vez por venta) de quienes respondieron, pagadas después de su respuesta y
 *   dentro de la misma ventana. Una venta que ya explica la campaña o la automatización (se tocó su enlace) está en sus
 *   ventas, no aquí: no es otra definición de venta, es la misma partida de otra forma.
 *
 * Todo en lote: una consulta para las respuestas de todas las fuentes y una lectura de las ventas (en caché con la
 * versión de la ingesta). Con periodo, solo los mensajes que salieron en él.
 */
final class ReplySales
{
    /** Fuente → columna de `messages`. */
    public const SOURCES = ['campaign' => 'campaign_id', 'flow' => 'flow_id'];

    public function __construct(private readonly MoneyGenerated $money) {}

    /**
     * @param  'campaign'|'flow'  $source
     * @param  list<string>  $ids  IDs internos
     * @return array{window_days: int, sources: array<string, array{replied: int, chat_sales: array{revenue: string, orders: int}}>,
     *     total: array{replied: int, chat_sales: array{revenue: string, orders: int}}}
     */
    public function handle(Workspace $workspace, string $source, array $ids, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array
    {
        $days = MoneyGenerated::clickDays($workspace);
        $out = ['window_days' => $days, 'sources' => [], 'total' => self::empty()];
        if ($ids === []) {
            return $out;
        }
        $col = self::SOURCES[$source];
        $replies = DB::table('messages as m')
            ->join('messages as i', function ($j) use ($days) {
                $j->on('i.workspace_id', '=', 'm.workspace_id')->on('i.contact_id', '=', 'm.contact_id')
                    ->on('i.channel_account_id', '=', 'm.channel_account_id')
                    ->where('i.direction', '=', 'in')
                    ->whereColumn('i.created_at', '>', 'm.sent_at')
                    ->whereRaw('i.created_at <= DATE_ADD(m.sent_at, INTERVAL ? DAY)', [$days]);
            })
            ->where('m.workspace_id', $workspace->id)->whereIn("m.{$col}", $ids)->where('m.direction', 'out')
            ->whereNotNull('m.sent_at')->whereNotNull('m.contact_id')
            ->whereNotIn('i.source_type', BusinessAppMessages::SOURCES)
            ->when($from, fn ($q, CarbonImmutable $f) => $q->where('m.sent_at', '>=', $f->utc()))
            ->when($to, fn ($q, CarbonImmutable $t) => $q->where('m.sent_at', '<', $t->utc()))
            ->groupBy("m.{$col}", 'm.contact_id')
            ->selectRaw("m.{$col} AS source_id, m.contact_id, MIN(i.created_at) AS replied_at")
            ->get();
        $replied = [];
        $chat = [];
        if ($replies->isEmpty()) {
            return self::bySource($out, $ids, $replied, $chat);
        }

        $at = fn (mixed $v): CarbonImmutable => CarbonImmutable::parse((string) $v, 'UTC');
        $first = $at($replies->min('replied_at'));
        $last = $at($replies->max('replied_at'))->addDays($days)->addSecond();
        $sales = $this->conversationSales($workspace, $first, $last);
        $counted = [];
        foreach ($replies as $r) {
            $sid = (string) $r->source_id;
            $replied[$sid] = ($replied[$sid] ?? 0) + 1;
            $out['total']['replied']++;
            $since = $at($r->replied_at)->getTimestamp();
            $until = $since + $days * 86400;
            foreach ($sales[(string) $r->contact_id] ?? [] as $sale) {
                if ($sale['ts'] < $since || $sale['ts'] > $until || isset($counted[$sid][$sale['key']])) {
                    continue;
                }
                $counted[$sid][$sale['key']] = true;
                $chat[$sid] = self::plus($chat[$sid] ?? self::empty()['chat_sales'], $sale['amount']);
                if (! isset($counted[''][$sale['key']])) {
                    $counted[''][$sale['key']] = true;
                    $out['total']['chat_sales'] = self::plus($out['total']['chat_sales'], $sale['amount']);
                }
            }
        }

        return self::bySource($out, $ids, $replied, $chat);
    }

    /**
     * Cada fuente pedida con lo suyo (cero si nadie respondió).
     *
     * @param  array{window_days: int, sources: array<string, array{replied: int, chat_sales: array{revenue: string, orders: int}}>, total: array{replied: int, chat_sales: array{revenue: string, orders: int}}}  $out
     * @param  list<string>  $ids
     * @param  array<string, int>  $replied
     * @param  array<string, array{revenue: string, orders: int}>  $chat
     * @return array{window_days: int, sources: array<string, array{replied: int, chat_sales: array{revenue: string, orders: int}}>, total: array{replied: int, chat_sales: array{revenue: string, orders: int}}}
     */
    private static function bySource(array $out, array $ids, array $replied, array $chat): array
    {
        foreach ($ids as $id) {
            $out['sources'][$id] = ['replied' => $replied[$id] ?? 0, 'chat_sales' => $chat[$id] ?? self::empty()['chat_sales']];
        }

        return $out;
    }

    /**
     * Las ventas desde conversaciones del rango por contacto (`MoneyGenerated::listSales`), en caché con la versión de la
     * ingesta como el resto de los tableros.
     *
     * @return array<string, list<array{key: string, ts: int, amount: string}>>
     */
    private function conversationSales(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $key = 'reply-sales:'.$from->format('YmdHis').':'.$to->format('YmdHis');

        /** @var array<string, list<array{key: string, ts: int, amount: string}>> */
        return MetricQueryRunner::remember($workspace, $key, function () use ($workspace, $from, $to): array {
            $byContact = [];
            foreach ($this->money->listSales($workspace, $from, $to, 'conversations', PHP_INT_MAX)['rows'] as $sale) {
                if ($sale['contact_id'] === null || $sale['at'] === null) {
                    continue;
                }
                $byContact[$sale['contact_id']][] = ['key' => $sale['kind'].':'.$sale['id'], 'ts' => CarbonImmutable::parse($sale['at'])->getTimestamp(), 'amount' => $sale['amount']];
            }

            return $byContact;
        });
    }

    /** @return array{replied: int, chat_sales: array{revenue: string, orders: int}} */
    private static function empty(): array
    {
        return ['replied' => 0, 'chat_sales' => ['revenue' => '0.00', 'orders' => 0]];
    }

    /**
     * @param  array{revenue: string, orders: int}  $sum
     * @return array{revenue: string, orders: int}
     */
    private static function plus(array $sum, string $amount): array
    {
        return ['revenue' => Decimal::add($sum['revenue'], $amount), 'orders' => $sum['orders'] + 1];
    }
}
