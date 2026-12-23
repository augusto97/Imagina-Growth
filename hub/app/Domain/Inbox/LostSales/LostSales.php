<?php

declare(strict_types=1);

namespace App\Domain\Inbox\LostSales;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Support\ChatPayments;
use App\Domain\Inbox\Support\PersonalTalk;
use App\Domain\Intelligence\Ai\Features\Classifiers\ClassifyInboundMessage;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Ventas que se quedaron en los chats (0.50.0, modulos.md M11): **la** regla de qué chat con intención de compra no
 * cerró, cuánto valía y por qué se quedó. Es la métrica guía al revés.
 *
 * Una persona entra si, en los últimos `days` días, su chat dio una señal de compra y desde entonces no compró:
 * - Señales: el cliente escribió con intención de compra (`conversations.purchase_intent_at`, `ClassifyInboundMessage`),
 *   el agente con IA le armó un carrito (`ai_agent_turns.cart_id`) o hizo un pedido sin pagar (`ChatPayments::STATUSES`)
 *   mientras escribía por el chat.
 * - Se quedó: la señal y el último mensaje **del cliente** tienen más de `QUIET_HOURS` (si sigue hablando, aún no se
 *   perdió; un mensaje nuestro sin respuesta, como el de recuperarla, no la saca de la lista).
 * - No compró: ningún pedido pagado (sin cancelados, fallidos ni reembolsados) ni lead ganado desde la señal (con
 *   `SLACK_HOURS` antes, por si pagó y siguió preguntando). Se cruza con los pedidos reales, no con la atribución.
 * - Fuera: personas fusionadas, relaciones sin marketing (familia, equipo, proveedores) y chats leídos con seguridad como
 *   personales (`PersonalTalk`), salvo que el equipo haya dicho que es cliente.
 *
 * El valor, en este orden (`value_source`): el pedido sin pagar, el carrito, el lead abierto o, si no hay nada, el
 * valor promedio de un pedido de los últimos `AOV_DAYS` (`average`; null si la tienda no tiene ventas). La causa, la
 * primera que se cumple (`CAUSES`): nadie le respondió, no pagó el pedido, no compró el carrito, le respondimos tarde,
 * tuvo una queja o dejó de responder. Una persona, una fila (su chat con la señal más reciente). Corre con el espacio de
 * trabajo activo; siempre filtra por `workspace_id`.
 */
final class LostSales
{
    public const CAUSES = ['no_reply', 'unpaid_order', 'cart_sent', 'slow_reply', 'complaint', 'went_quiet'];

    /** Los periodos del informe, en días; la lista de «uno por uno» usa el mismo. */
    public const RANGES = [7, 30, 90];

    public const DAYS = 30;

    /** Sin mensajes del cliente desde hace estas horas: si todavía conversa, la venta no se ha perdido. */
    public const QUIET_HOURS = 24;

    /** Una compra hasta estas horas antes de la señal también cuenta (pagó y siguió preguntando por el envío). */
    public const SLACK_HOURS = 2;

    /** El cliente esperó a una persona más de esto (0.76.0, `ResponseClock`; lo que contestó la IA no cuenta): «Le respondimos tarde». */
    public const SLOW_REPLY_MINUTES = 60;

    /** Un pedido pagado en estos días después del mensaje de recuperación cuenta como recuperado. */
    public const RECOVERY_DAYS = 7;

    /** Un pedido sin pagar cuenta si el cliente escribió por el chat desde estos días antes de hacerlo. */
    public const CHAT_DAYS = 3;

    /** Los días del valor promedio de un pedido (el valor cuando no hay pedido, carrito ni lead). */
    public const AOV_DAYS = 90;

    /** Desde esta confianza, la intención de compra del clasificador es una señal. */
    public const PURCHASE_CONFIDENCE = 0.6;

    /** Cuántas personas trae la lista (las de más valor primero). El informe las cuenta todas (0.84.0). */
    public const MAX = 500;

    /** Cuántos chats se revisan por señal (los más recientes); si hay más, el informe lo dice (`capped`). */
    private const CANDIDATES = 5_000;

    private const NOT_SALES = ['cancelled', 'failed', 'refunded'];

    /**
     * La lista: las `MAX` personas de más valor (sin valor al final), todas o de una causa.
     *
     * @return list<array{contact_id: string, conversation_id: string, signal_at: string, signals: list<string>, cause: string,
     *     value: string|null, value_source: string|null, order_id: string|null, order_number: string|null, pay_url: bool, last_message_at: string|null}>
     */
    public function rows(Workspace $workspace, int $days = self::DAYS, ?CarbonImmutable $now = null, ?string $cause = null): array
    {
        $rows = $this->all($workspace, $days, $now ?? CarbonImmutable::now())['rows'];
        if ($cause !== null) {
            $rows = array_values(array_filter($rows, fn (array $row) => $row['cause'] === $cause));
        }

        return array_slice($rows, 0, self::MAX);
    }

    /**
     * Todas las personas con una venta que se quedó, de más a menos valor. `capped`: alguna señal tiene más chats de los que se
     * revisan (`CANDIDATES`).
     *
     * @return array{rows: list<array{contact_id: string, conversation_id: string, signal_at: string, signals: list<string>, cause: string,
     *     value: string|null, value_source: string|null, order_id: string|null, order_number: string|null, pay_url: bool, last_message_at: string|null}>, capped: bool}
     */
    private function all(Workspace $workspace, int $days, CarbonImmutable $now): array
    {
        $from = $now->subDays(self::days($days));
        $quiet = $now->subHours(self::QUIET_HOURS);
        $ws = $workspace->id;

        /** @var array<string, array{at: CarbonImmutable, kinds: array<string, true>}> $signals por conversación */
        $signals = [];
        $add = function (string $conversationId, mixed $at, string $kind) use (&$signals): void {
            $at = CarbonImmutable::parse((string) $at);
            $current = $signals[$conversationId] ?? null;
            $signals[$conversationId] = [
                'at' => $current === null || $at->greaterThan($current['at']) ? $at : $current['at'],
                'kinds' => ($current['kinds'] ?? []) + [$kind => true],
            ];
        };

        $intents = DB::table('conversations')->where('workspace_id', $ws)->whereBetween('purchase_intent_at', [$from, $quiet])
            ->orderByDesc('purchase_intent_at')->limit(self::CANDIDATES)->get(['id', 'purchase_intent_at']);
        foreach ($intents as $row) {
            $add((string) $row->id, $row->purchase_intent_at, 'intent');
        }
        $agentCarts = DB::table('ai_agent_turns')->where('workspace_id', $ws)->whereNotNull('cart_id')->where('is_test', false)
            ->whereBetween('created_at', [$from, $quiet])->groupBy('conversation_id')
            ->selectRaw('conversation_id, MAX(created_at) AS at')->orderByDesc('at')->limit(self::CANDIDATES)->get();
        foreach ($agentCarts as $row) {
            $add((string) $row->conversation_id, $row->at, 'cart');
        }
        // Un pedido sin pagar de alguien que escribía por el chat: la señal es el pedido.
        $unpaid = DB::table('orders')->where('workspace_id', $ws)->where('is_paid', false)->where('is_cod', false)->whereIn('status', ChatPayments::STATUSES)
            ->whereNotNull('contact_id')->whereBetween('created_at', [$from, $quiet])->groupBy('contact_id')
            ->selectRaw('contact_id, MAX(created_at) AS at')->orderByDesc('at')->limit(self::CANDIDATES)->pluck('at', 'contact_id')->all();
        $capped = max(count($intents), count($agentCarts), count($unpaid)) >= self::CANDIDATES;
        foreach (array_chunk(array_keys($unpaid), 1000) as $chunk) {
            $chats = DB::table('conversations')->where('workspace_id', $ws)->whereIn('contact_id', $chunk)
                ->where('last_inbound_at', '>=', $from->subDays(self::CHAT_DAYS))->orderBy('last_message_at')
                ->get(['id', 'contact_id', 'last_inbound_at']);
            foreach ($chats as $chat) {
                $orderAt = CarbonImmutable::parse((string) $unpaid[$chat->contact_id]);
                if (CarbonImmutable::parse((string) $chat->last_inbound_at)->greaterThanOrEqualTo($orderAt->subDays(self::CHAT_DAYS))) {
                    $add((string) $chat->id, $orderAt, 'order');
                }
            }
        }
        $none = ['rows' => [], 'capped' => $capped];
        if ($signals === []) {
            return $none;
        }

        // Los chats: que estén quietos y no sean personales; una fila por persona (la señal más reciente).
        $byContact = [];
        foreach (array_chunk(array_keys($signals), 1000) as $chunk) {
            $chats = DB::table('conversations')->where('workspace_id', $ws)->whereIn('id', $chunk)
                ->get(['id', 'contact_id', 'last_inbound_at', 'last_message_at', 'awaiting_since', 'intent', 'intent_confidence', 'labels', 'first_response_seconds']);
            $personal = $chats->filter(self::personal(...))->pluck('contact_id', 'id')->all();
            // «No, es cliente» del equipo manda sobre lo que se leyó.
            $personal = $personal === [] ? [] : array_diff($personal, Contact::query()->whereIn('id', array_unique($personal))
                ->where('relationship', ContactRelationship::CUSTOMER)->pluck('id')->all());
            foreach ($chats as $chat) {
                // Si el cliente sigue escribiendo, la venta no se ha perdido (un mensaje nuestro sin respuesta no cuenta).
                if ($chat->last_inbound_at !== null && CarbonImmutable::parse((string) $chat->last_inbound_at)->greaterThan($quiet)) {
                    continue;
                }
                if (isset($personal[$chat->id])) {
                    continue;
                }
                $signal = $signals[(string) $chat->id];
                $previous = $byContact[(string) $chat->contact_id] ?? null;
                if ($previous !== null && $previous['signal']['at']->greaterThanOrEqualTo($signal['at'])) {
                    $byContact[(string) $chat->contact_id]['signal']['kinds'] += $signal['kinds'];

                    continue;
                }
                if ($previous !== null) {
                    $signal['kinds'] += $previous['signal']['kinds'];
                }
                $byContact[(string) $chat->contact_id] = ['chat' => $chat, 'signal' => $signal];
            }
        }
        if ($byContact === []) {
            return $none;
        }

        // Las personas: sin fusionar y con una relación de negocio.
        $contactIds = array_keys($byContact);
        $without = ContactRelationship::keysWithout('marketing');
        $alive = [];
        foreach (array_chunk($contactIds, 1000) as $chunk) {
            $alive += array_fill_keys(Contact::query()->whereIn('id', $chunk)->whereNull('merged_into_id')
                ->where(fn ($q) => $q->whereNull('relationship')->orWhereNotIn('relationship', $without))
                ->pluck('id')->map(fn ($id) => (string) $id)->all(), true);
        }
        $byContact = array_intersect_key($byContact, $alive);
        if ($byContact === []) {
            return $none;
        }
        $contactIds = array_keys($byContact);
        $slack = $from->subHours(self::SLACK_HOURS);

        // Cruzado con lo real: un pedido pagado o un lead ganado desde la señal la saca de la lista.
        $paid = $this->latestPer('orders', $ws, $contactIds, fn ($q) => $q->where('is_paid', true)->whereNotIn('status', self::NOT_SALES)
            ->where('paid_at', '>=', $slack), 'paid_at');
        $won = $this->latestPer('leads', $ws, $contactIds, fn ($q) => $q->where('won_at', '>=', $slack), 'won_at');
        foreach ($byContact as $contactId => $item) {
            $closedAt = max($paid[$contactId] ?? '', $won[$contactId] ?? '');
            if ($closedAt !== '' && CarbonImmutable::parse($closedAt)->greaterThanOrEqualTo($item['signal']['at']->subHours(self::SLACK_HOURS))) {
                unset($byContact[$contactId]);
            }
        }
        if ($byContact === []) {
            return $none;
        }

        // El valor: el pedido sin pagar, el carrito, el lead abierto o el valor promedio de un pedido.
        $orders = [];
        $carts = [];
        $leads = [];
        foreach (array_chunk(array_keys($byContact), 1000) as $chunk) {
            foreach (DB::table('orders')->where('workspace_id', $ws)->whereIn('contact_id', $chunk)->where('is_paid', false)->where('is_cod', false)
                ->whereIn('status', ChatPayments::STATUSES)->where('created_at', '>=', $from)->orderBy('created_at')
                ->get(['id', 'contact_id', 'number', 'external_id', 'total_ws', 'pay_url']) as $order) {
                $orders[(string) $order->contact_id] = $order;
            }
            foreach (DB::table('carts')->where('workspace_id', $ws)->whereIn('contact_id', $chunk)->whereIn('status', ['active', 'abandoned', 'expired'])
                ->where('last_activity_at', '>=', $from)->where('subtotal_ws', '>', 0)->orderBy('last_activity_at')
                ->get(['contact_id', 'subtotal_ws', 'last_activity_at']) as $cart) {
                $carts[(string) $cart->contact_id] = $cart;
            }
            $leads += DB::table('leads')->where('workspace_id', $ws)->whereIn('contact_id', $chunk)->whereNull('won_at')->whereNull('lost_at')
                ->where('value_ws', '>', 0)->orderBy('created_at')->pluck('value_ws', 'contact_id')->all();
        }
        $average = null;

        $rows = [];
        foreach ($byContact as $contactId => $item) {
            $chat = $item['chat'];
            $signal = $item['signal'];
            $order = $orders[$contactId] ?? null;
            $cart = $carts[$contactId] ?? null;
            $cartAfter = $cart !== null && CarbonImmutable::parse((string) $cart->last_activity_at)->greaterThanOrEqualTo($signal['at']->subDay());
            [$value, $source] = match (true) {
                $order !== null && (float) $order->total_ws > 0 => [Decimal::of((string) $order->total_ws), 'order'],
                $cartAfter => [Decimal::of((string) $cart->subtotal_ws), 'cart'],
                isset($leads[$contactId]) => [Decimal::of((string) $leads[$contactId]), 'lead'],
                default => [$average ??= $this->averageOrder($ws, $now), 'average'],
            };
            if ($value === '') {
                [$value, $source] = [null, null];
            }
            $rows[] = [
                'contact_id' => $contactId,
                'conversation_id' => (string) $chat->id,
                'signal_at' => $signal['at']->toIso8601String(),
                'signals' => array_keys($signal['kinds']),
                'cause' => self::cause($chat->awaiting_since !== null, $order !== null, isset($signal['kinds']['cart']) || $cartAfter,
                    $chat->first_response_seconds !== null ? (int) $chat->first_response_seconds : null, $chat->intent === 'complaint'),
                'value' => $value,
                'value_source' => $source,
                'order_id' => $order !== null ? (string) $order->id : null,
                'order_number' => $order !== null ? (string) ($order->number ?? $order->external_id) : null,
                'pay_url' => $order !== null && $order->pay_url !== null,
                'last_message_at' => $chat->last_message_at !== null ? CarbonImmutable::parse((string) $chat->last_message_at)->toIso8601String() : null,
            ];
        }
        usort($rows, fn (array $a, array $b) => [(float) ($b['value'] ?? -1), $b['signal_at'], $a['contact_id']] <=> [(float) ($a['value'] ?? -1), $a['signal_at'], $b['contact_id']]);

        return ['rows' => $rows, 'capped' => $capped];
    }

    /** ¿Lo que guarda el chat dice con seguridad que es una charla personal? */
    private static function personal(\stdClass $chat): bool
    {
        $labels = is_string($chat->labels) ? (array) json_decode($chat->labels, true) : [];

        return PersonalTalk::read($chat->intent, $chat->intent_confidence) || in_array(ClassifyInboundMessage::PERSONAL_LABEL, $labels, true);
    }

    /**
     * El informe: cuántas, cuánto valían y por qué, y lo que se recuperó con un mensaje en el periodo. Las cuenta todas; la lista
     * trae hasta `list_max`.
     *
     * @return array{days: int, currency: string, chats: int, value: string, estimated: int, by_cause: list<array{cause: string, chats: int, value: string}>,
     *     recovered: array{sent: int, chats: int, revenue: string}, average_order_value: string|null, quiet_hours: int, recovery_days: int, list_max: int, capped: bool}
     */
    public function summary(Workspace $workspace, int $days = self::DAYS, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $days = self::days($days);
        ['rows' => $rows, 'capped' => $capped] = $this->all($workspace, $days, $now);
        $chatsBy = array_fill_keys(self::CAUSES, 0);
        $valueBy = array_fill_keys(self::CAUSES, '0.00');
        $total = '0.00';
        $estimated = 0;
        foreach ($rows as $row) {
            $chatsBy[$row['cause']] = ($chatsBy[$row['cause']] ?? 0) + 1;
            if ($row['value'] !== null) {
                $valueBy[$row['cause']] = Decimal::add($valueBy[$row['cause']] ?? '0.00', $row['value']);
                $total = Decimal::add($total, $row['value']);
            }
            if ($row['value_source'] === 'average') {
                $estimated++;
            }
        }
        $causes = [];
        foreach (self::CAUSES as $cause) {
            if ($chatsBy[$cause] > 0) {
                $causes[] = ['cause' => $cause, 'chats' => $chatsBy[$cause], 'value' => $valueBy[$cause]];
            }
        }
        usort($causes, fn (array $a, array $b) => [$b['chats'], (float) $b['value']] <=> [$a['chats'], (float) $a['value']]);

        return [
            'days' => $days,
            'currency' => (string) ($workspace->currency ?: 'COP'),
            'chats' => count($rows),
            'value' => $total,
            'estimated' => $estimated,
            'by_cause' => $causes,
            'recovered' => $this->recovered($workspace, $now->subDays($days), $now),
            'average_order_value' => ($aov = $this->averageOrder($workspace->id, $now)) !== '' ? $aov : null,
            'quiet_hours' => self::QUIET_HOURS,
            'recovery_days' => self::RECOVERY_DAYS,
            'list_max' => self::MAX,
            'capped' => $capped,
        ];
    }

    /**
     * Lo recuperado: los mensajes de recuperación enviados en el periodo y las personas que pagaron un pedido en los
     * `RECOVERY_DAYS` siguientes (cada pedido una vez, el primero después del mensaje).
     *
     * @return array{sent: int, chats: int, revenue: string}
     */
    public function recovered(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $ws = $workspace->id;
        $rows = DB::table('chat_recoveries as r')->where('r.workspace_id', $ws)->whereBetween('r.sent_at', [$from, $to])
            ->select(['r.id', 'r.contact_id'])
            ->selectSub(fn ($q) => $q->from('orders as o')->select('o.id')->where('o.workspace_id', $ws)->whereColumn('o.contact_id', 'r.contact_id')
                ->where('o.is_paid', true)->whereNotIn('o.status', self::NOT_SALES)->whereColumn('o.paid_at', '>=', 'r.sent_at')
                ->whereRaw('o.paid_at < DATE_ADD(r.sent_at, INTERVAL '.self::RECOVERY_DAYS.' DAY)')->orderBy('o.paid_at')->limit(1), 'order_id')
            ->get();
        $orderIds = array_values(array_unique(array_filter($rows->pluck('order_id')->map(fn ($v) => $v !== null ? (string) $v : null)->all())));
        $revenue = '0.00';
        foreach (array_chunk($orderIds, 1000) as $chunk) {
            foreach (DB::table('orders')->where('workspace_id', $ws)->whereIn('id', $chunk)->pluck('total_ws') as $amount) {
                $revenue = Decimal::add($revenue, (string) ($amount ?? '0'));
            }
        }
        $contacts = $rows->filter(fn ($r) => $r->order_id !== null)->pluck('contact_id')->unique()->count();

        return ['sent' => $rows->count(), 'chats' => $contacts, 'revenue' => $revenue];
    }

    /** La causa en palabras (la misma de la pantalla, `lostSales.causes.*`). */
    public static function causeLabel(string $cause): string
    {
        return match ($cause) {
            'no_reply' => __('Nadie le respondió'),
            'unpaid_order' => __('No pagó el pedido'),
            'cart_sent' => __('No compró el carrito'),
            'slow_reply' => __('Le respondimos tarde'),
            'complaint' => __('Tuvo una queja'),
            default => __('Dejó de responder'),
        };
    }

    /** El periodo válido más cercano (`RANGES`). */
    public static function days(int $days): int
    {
        return in_array($days, self::RANGES, true) ? $days : self::DAYS;
    }

    /** La causa, la primera que se cumple (`CAUSES`). */
    private static function cause(bool $awaiting, bool $unpaidOrder, bool $cart, ?int $firstResponseSeconds, bool $complaint): string
    {
        return match (true) {
            $awaiting => 'no_reply',
            $unpaidOrder => 'unpaid_order',
            $cart => 'cart_sent',
            $firstResponseSeconds !== null && $firstResponseSeconds > self::SLOW_REPLY_MINUTES * 60 => 'slow_reply',
            $complaint => 'complaint',
            default => 'went_quiet',
        };
    }

    /**
     * La fecha más reciente por persona de una tabla del espacio de trabajo.
     *
     * @param  list<string>  $contactIds
     * @param  callable(Builder): mixed  $where
     * @param  'paid_at'|'won_at'  $column
     * @return array<string, string>
     */
    private function latestPer(string $table, string $ws, array $contactIds, callable $where, string $column): array
    {
        $out = [];
        foreach (array_chunk($contactIds, 1000) as $chunk) {
            $query = DB::table($table)->where('workspace_id', $ws)->whereIn('contact_id', $chunk);
            $where($query);
            $query->groupBy('contact_id')->select('contact_id')->selectRaw(match ($column) {
                'paid_at' => 'MAX(paid_at) AS at',
                'won_at' => 'MAX(won_at) AS at',
            });
            foreach ($query->get() as $row) {
                $out[(string) $row->contact_id] = (string) $row->at;
            }
        }

        return $out;
    }

    /** El valor promedio de un pedido pagado de los últimos `AOV_DAYS` ('' si no hay ventas). */
    private function averageOrder(string $ws, CarbonImmutable $now): string
    {
        $avg = DB::table('orders')->where('workspace_id', $ws)->where('is_paid', true)->whereNotIn('status', self::NOT_SALES)
            ->where('paid_at', '>=', $now->subDays(self::AOV_DAYS))->where('total_ws', '>', 0)->avg('total_ws');

        return $avg !== null && (float) $avg > 0 ? number_format((float) $avg, 2, '.', '') : '';
    }
}
