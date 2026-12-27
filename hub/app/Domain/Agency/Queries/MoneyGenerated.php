<?php

declare(strict_types=1);

namespace App\Domain\Agency\Queries;

use App\Analytics\Semantic\Period;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Support\BroughtLeads;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Cache\RequestMemo;
use App\Support\Ids\PrefixedId;
use App\Support\Money\Decimal;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * «Todo módulo muestra el dinero que generó» (CLAUDE.md §3.7): las ventas pagadas
 * de un periodo que la plataforma ayudó a cerrar, por módulo. Cada pedido cuenta
 * **una sola vez**, en el primer módulo que lo explica según este orden:
 *
 *   afiliados → referidos → flujos → campañas → agente de IA → bandeja →
 *   captación en el sitio → carritos recuperados → otros mensajes →
 *   recomendaciones de la tienda → banners
 *
 * Las recomendaciones y los banners (0.30.0, W5) van al final: un clic en ellos solo cuenta si nada anterior explica el
 * pedido (`orders.attributed_reco_kind` y `attributed_banner_id`, OnsiteCommerceAttributor).
 *
 * Fuentes: `orders.attributed_*` (atribución, hub/CLAUDE.md §9), los carritos que
 * armó el agente (`ai_agent_turns.cart_id`), los mensajes de la bandeja
 * (`messages.source_type = inbox`) y los carritos recuperados
 * (`carts.recovered_order_id`). Ventas = `total_ws` de los pedidos pagados en el
 * periodo, sin los cancelados, fallidos ni reembolsados.
 *
 * Negocios de servicios (M18), sin pedidos: cada lead ganado en el periodo suma su
 * valor (`leads.value_ws`) a las ventas del negocio, y al dinero generado si la
 * plataforma lo captó: formulario o WhatsApp → `leads`, página de reservas →
 * `bookings`, cotizador → `quotes`. Los leads creados a mano o por la API cuentan
 * como ventas, no como dinero generado. Un lead ganado es una venta, igual que un pedido.
 *
 * **Lo que se paga por partes** (0.85.0, `LeadMoney`): de un lead que ganó un pago cuenta lo que ya pagó, cada pago en su fecha, y no
 * su valor completo; es una fila `charge` por pago, con el módulo, el canal y el chat de su lead. El que ganó el equipo cuenta con su
 * valor el día en que lo ganó. Los pagos de la misma venta (los de un lead, o el anticipo y el saldo de una cita) llevan el mismo
 * `deal` y son una sola venta en el periodo: `count` es 1 en el primero y 0 en los demás, que solo suman dinero.
 *
 * La usan el panel de agencia, el reporte mensual y cualquier pantalla que
 * quiera el dinero generado.
 *
 * **Ventas desde conversaciones** (0.15.0, la métrica que guía, docs/estrategia.md §5 e inteligencia.md §1):
 * `fromConversations` suma, con la misma regla de una sola vez por venta, las que explica un chat: el agente de IA
 * (`ai_agent`: armó el carrito en el chat y se pagó, o el cliente tocó un enlace de un mensaje que escribió la IA —el
 * evento `message` con actor `ai`, 0.26.1—), el equipo desde la bandeja (`inbox`: el cliente tocó un enlace de un
 * mensaje que escribió una persona dentro de la ventana de atribución, `attribution.click_days`) y, en servicios, los leads
 * ganados que llegaron por WhatsApp, Messenger o Instagram. Una venta que ya explica una automatización o una campaña
 * (que va antes en el orden) no cuenta aquí: sale en su estrategia. `listSales` da las ventas que forman la cifra.
 *
 * Varios agentes (0.23.0, docs/diseno/varios-agentes.md §3.6): `fromConversations` reparte las ventas de la IA por agente
 * (`agents`: clave → {revenue, orders}; `main` para el principal) con el agente del turno que armó el carrito (el último
 * turno con ese carrito, `ai_agent_turns.ai_agent_id`) o que envió el mensaje (`reply_message_id`); los de antes de la
 * 0.23.0 son del principal.
 *
 * **Una sola cifra de lo que vendió la IA** (0.26.1, E10): el Inicio («La cerró la IA»), el estudio del agente («Ventas
 * del agente», `AgentPerformance` y «Por revisar») y las métricas de la bandeja salen de aquí (`aiSales` y `listSales`);
 * no la vuelvas a contar con los carritos del agente.
 *
 * @phpstan-type SaleRow array{kind: string, id: string, number: string|null, contact_id: string|null, at: string|null, amount: string, module: string|null, source: string|null, channel: string, conversation: string|null, agent: string|null, message: string|null, deal: string, count: int}
 * @phpstan-type ListedSale array{kind: string, id: string, number: string|null, amount: string, at: string|null, by: string, contact_id: string|null, message: string|null, module: string|null, source: string|null, deal: string, count: int}
 */
final class MoneyGenerated
{
    public const MODULES = ['affiliates', 'referrals', 'flows', 'campaigns', 'ai_agent', 'inbox', 'widgets', 'recovered_carts', 'messages', 'recommendations', 'banners',
        'leads', 'bookings', 'quotes'];

    /** Las partes de «Tu dinero del mes» (`parts()`, 0.29.0): los chats (IA, equipo y leads), automatizaciones, campañas y lo demás. */
    public const PARTS = ['ai', 'team', 'leads', 'flows', 'campaigns', 'other'];

    /** Canales del dinero generado (`byChannel`), en el orden en que se muestran. */
    public const CHANNELS = ['whatsapp', 'email', 'sms', 'social', 'web', 'referrals', 'ads', 'other'];

    /** Origen del lead (leads.origin) → módulo que lo captó. Los que no están (a mano, API) son ventas, no dinero generado. */
    public const LEAD_ORIGINS = ['form' => 'leads', 'whatsapp' => 'leads', 'messenger' => 'leads', 'instagram' => 'leads', 'web_chat' => 'leads', 'email' => 'leads', 'landing' => 'leads',
        'meta_lead_ads' => 'leads', 'google_lead_form' => 'leads', 'linkedin_lead_form' => 'leads', 'booking' => 'bookings', 'quote' => 'quotes'];

    /** Origen del lead → canal por el que llegó (`byChannel`). */
    private const LEAD_CHANNELS = ['form' => 'web', 'landing' => 'web', 'web_chat' => 'web', 'booking' => 'web', 'quote' => 'web', 'whatsapp' => 'whatsapp',
        'email' => 'email', 'messenger' => 'social', 'instagram' => 'social', 'meta_lead_ads' => 'ads', 'google_lead_form' => 'ads', 'linkedin_lead_form' => 'ads'];

    /** Leads que llegaron por un chat (cuentan en las ventas desde conversaciones). */
    private const CHAT_ORIGINS = ['whatsapp', 'messenger', 'instagram', 'web_chat', 'email'];

    /** La lista de ventas de un periodo en la memoria de la petición (`RequestMemo`): hasta cuántas ventas y cuántos periodos. */
    public const MEMO_BUCKET = 'money.sales';

    public const MEMO_MAX_ROWS = 20000;

    public const MEMO_MAX_KEYS = 6;

    /** IDs por consulta al buscar los carritos y los mensajes de los pedidos del periodo. */
    private const CHUNK = 1000;

    /** Ventana de atribución por clic cuando el espacio de trabajo no la cambió (MessageAttributor). */
    public const DEFAULT_CLICK_DAYS = 5;

    /** Estados de un pedido pagado que no son venta. */
    private const NOT_SALES = ['cancelled', 'failed', 'refunded'];

    /** Canal del mensaje (messages.channel) o del chat (channel_accounts.channel) → canal del dinero generado. */
    private const MESSAGE_CHANNELS = ['whatsapp' => 'whatsapp', 'email' => 'email', 'sms' => 'sms', 'messenger' => 'social', 'instagram' => 'social', 'web' => 'web'];

    /**
     * @return array{currency: string, from: string, to: string, total: string, orders: int, store_total: string, store_orders: int,
     *     share_pct: float, modules: list<array{key: string, revenue: string, orders: int}>}
     */
    public function forWorkspace(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $modules = array_fill_keys(self::MODULES, ['revenue' => '0.00', 'orders' => 0]);
        $store = '0.00';
        $total = '0.00';
        $count = 0;
        $sales = 0;
        foreach ($this->sales($workspace, $from, $to) as $sale) {
            $store = Decimal::add($store, $sale['amount']);
            $sales += $sale['count'];
            $key = $sale['module'];
            if ($key === null || ! isset($modules[$key])) {
                continue;
            }
            $modules[$key]['revenue'] = Decimal::add($modules[$key]['revenue'], $sale['amount']);
            $modules[$key]['orders'] += $sale['count'];
            $total = Decimal::add($total, $sale['amount']);
            $count += $sale['count'];
        }

        $list = [];
        foreach ($modules as $key => $m) {
            $list[] = ['key' => $key, 'revenue' => $m['revenue'], 'orders' => $m['orders']];
        }
        usort($list, fn (array $a, array $b) => (float) $b['revenue'] <=> (float) $a['revenue']);

        return [
            'currency' => (string) ($workspace->currency ?: 'COP'),
            'from' => $from->toDateString(),
            'to' => $to->subSecond()->toDateString(),
            'total' => $total,
            'orders' => $count,
            'store_total' => $store,
            'store_orders' => $sales,
            'share_pct' => (float) $store > 0 ? round((float) $total / (float) $store * 100, 1) : 0.0,
            'modules' => $list,
        ];
    }

    /**
     * El mismo dinero generado, con la fuente de cada venta: por módulo y, dentro de flujos, campañas, captación en
     * el sitio, recomendaciones y banners, por flujo, campaña, widget, tipo de recomendación o banner. Con la misma regla
     * de una sola vez por pedido, así la suma de las fuentes es el total de `forWorkspace`. Lo usan las estrategias y el
     * Inicio para el desglose por estrategia.
     *
     * @return array{total: string, orders: int, modules: array<string, array{revenue: string, orders: int}>,
     *     flows: array<string, array{revenue: string, orders: int}>, campaigns: array<string, array{revenue: string, orders: int}>,
     *     widgets: array<string, array{revenue: string, orders: int}>, recommendations: array<string, array{revenue: string, orders: int}>,
     *     banners: array<string, array{revenue: string, orders: int}>}
     */
    public function bySource(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = ['total' => '0.00', 'orders' => 0, 'modules' => [], 'flows' => [], 'campaigns' => [], 'widgets' => [], 'recommendations' => [], 'banners' => []];
        foreach ($this->sales($workspace, $from, $to) as $sale) {
            $module = $sale['module'];
            if ($module === null) {
                continue;
            }
            $out['total'] = Decimal::add($out['total'], $sale['amount']);
            $out['orders'] += $sale['count'];
            $out['modules'][$module] = self::plus($out['modules'][$module] ?? null, $sale['amount'], $sale['count']);
            $bucket = match ($module) {
                'flows' => 'flows', 'campaigns' => 'campaigns', 'widgets' => 'widgets', 'recommendations' => 'recommendations', 'banners' => 'banners', default => null,
            };
            if ($bucket !== null && $sale['source'] !== null) {
                $out[$bucket][$sale['source']] = self::plus($out[$bucket][$sale['source']] ?? null, $sale['amount']);
            }
        }

        return $out;
    }

    /**
     * Las ventas de las recomendaciones y los banners de la tienda (0.30.0, W5) por tipo, por banner y por día en la zona
     * del espacio de trabajo, con la regla de `sales()`: cada pedido una sola vez y solo si ningún módulo anterior lo
     * explica (la suma por tipo es la del módulo `recommendations` de `forWorkspace`, y la de banners la de `banners`).
     * La usa la pantalla de resultados de las recomendaciones y los banners (OnsiteCommerceStats).
     *
     * @return array{recommendations: array<string, array{revenue: string, orders: int}>, banners: array<string, array{revenue: string, orders: int}>,
     *     days: array<string, array{recommendations: array{revenue: string, orders: int}, banners: array{revenue: string, orders: int}}>}
     */
    public function onsiteCommerce(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        $out = ['recommendations' => [], 'banners' => [], 'days' => []];
        foreach ($this->sales($workspace, $from, $to) as $sale) {
            $module = $sale['module'];
            if (($module !== 'recommendations' && $module !== 'banners') || $sale['source'] === null) {
                continue;
            }
            $out[$module][$sale['source']] = self::plus($out[$module][$sale['source']] ?? null, $sale['amount']);
            $day = $sale['at'] !== null ? CarbonImmutable::parse($sale['at'])->setTimezone($tz)->toDateString() : null;
            if ($day !== null) {
                $out['days'][$day] ??= ['recommendations' => ['revenue' => '0.00', 'orders' => 0], 'banners' => ['revenue' => '0.00', 'orders' => 0]];
                $current = $out['days'][$day][$module];
                $out['days'][$day][$module] = self::plus($current['orders'] > 0 ? $current : null, $sale['amount']);
            }
        }

        return $out;
    }

    /**
     * El dinero generado de estas automatizaciones o campañas (`$module`: flows | campaigns), sumado en la base por fuente
     * para las listas y los reportes (0.28.0, revisión de módulos M6). Es la misma regla de `sales()` para esos dos
     * módulos: pedidos pagados en el periodo sin cancelados, fallidos ni reembolsados, y cada pedido en el primer módulo
     * que lo explica (afiliados y referidos van antes que los flujos, y los flujos antes que las campañas). Sin periodo,
     * toda la vida de la fuente. Para un periodo da lo mismo que `bySource` (prueba en MoneyGeneratedTest).
     *
     * @param  'flows'|'campaigns'  $module
     * @param  list<string>  $ids  IDs internos
     * @return array<string, array{revenue: string, orders: int}>
     */
    public function forSources(Workspace $workspace, string $module, array $ids, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array
    {
        if ($ids === []) {
            return [];
        }
        $col = $module === 'flows' ? 'attributed_flow_id' : 'attributed_campaign_id';
        $rows = DB::table('orders')->where('workspace_id', $workspace->id)->where('is_paid', true)->whereNotIn('status', self::NOT_SALES)
            ->whereNotNull('paid_at')
            ->when($from, fn ($q, CarbonImmutable $f) => $q->where('paid_at', '>=', $f->utc()))
            ->when($to, fn ($q, CarbonImmutable $t) => $q->where('paid_at', '<', $t->utc()))
            ->whereNull('attributed_affiliate_id')->whereNull('attributed_referral_id')
            ->when($module === 'campaigns', fn ($q) => $q->whereNull('attributed_flow_id'))
            ->whereIn($col, $ids)
            ->groupBy($col)->selectRaw("{$col} AS source_id, COUNT(*) AS n, COALESCE(SUM(total_ws), 0) AS revenue")->get();
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->source_id] = ['revenue' => Decimal::of((string) $r->revenue), 'orders' => (int) $r->n];
        }

        return $out;
    }

    /**
     * El mismo dinero generado por el canal por el que llegó cada venta (una sola vez por venta, así la suma es el total
     * de `forWorkspace`): el canal del mensaje que la atribuyó o del chat donde se cerró (WhatsApp, correo, SMS, Messenger o
     * Instagram → `social`), `web` para lo que captó la web (widgets, carritos restaurados, formularios, reservas, cotizador
     * y el chat de la web), `referrals` para referidos y afiliados, `ads` para los leads de anuncios y `other` si el mensaje
     * o el chat ya no están. Lo usa el Resumen de Resultados.
     *
     * Quién la cerró no es un canal (0.84.0, auditoría 84 M3): antes lo del agente con IA iba aparte («Chats con el agente»)
     * y «WhatsApp» no lo incluía. `chats` dice cuánto de cada canal fue por un chat (la IA, el equipo o un cliente ganado);
     * sumado da `fromConversations`.
     *
     * @return list<array{channel: string, revenue: string, orders: int, chats: string}>
     */
    public function byChannel(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $sums = [];
        $chats = [];
        foreach ($this->sales($workspace, $from, $to) as $sale) {
            if ($sale['module'] === null) {
                continue;
            }
            $sums[$sale['channel']] = self::plus($sums[$sale['channel']] ?? null, $sale['amount'], $sale['count']);
            if ($sale['conversation'] !== null) {
                $chats[$sale['channel']] = Decimal::add($chats[$sale['channel']] ?? '0.00', $sale['amount']);
            }
        }
        $list = [];
        foreach (self::CHANNELS as $channel) {
            if (isset($sums[$channel])) {
                $list[] = ['channel' => $channel] + $sums[$channel] + ['chats' => $chats[$channel] ?? '0.00'];
            }
        }
        usort($list, fn (array $a, array $b) => (float) $b['revenue'] <=> (float) $a['revenue']);

        return $list;
    }

    /**
     * Las ventas desde conversaciones del periodo (0.15.0): total y cuántas, partidas en lo que cerró la IA, lo que
     * cerró el equipo desde la bandeja y los clientes ganados que llegaron por un chat; con las ventas totales del
     * negocio para el porcentaje y la ventana de atribución en días («Cómo lo contamos»).
     *
     * @return array{currency: string, from: string, to: string, total: string, orders: int, ai: array{revenue: string, orders: int},
     *     team: array{revenue: string, orders: int}, leads: array{revenue: string, orders: int}, agents: array<string, array{revenue: string, orders: int}>,
     *     store_total: string, share_pct: float, window_days: int}
     */
    public function fromConversations(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $parts = ['ai' => ['revenue' => '0.00', 'orders' => 0], 'team' => ['revenue' => '0.00', 'orders' => 0], 'leads' => ['revenue' => '0.00', 'orders' => 0]];
        $total = '0.00';
        $count = 0;
        $store = '0.00';
        $agents = [];
        $keys = null;
        foreach ($this->sales($workspace, $from, $to) as $sale) {
            $store = Decimal::add($store, $sale['amount']);
            $by = $sale['conversation'];
            if ($by === null) {
                continue;
            }
            $parts[$by] = self::plus($parts[$by], $sale['amount'], $sale['count']);
            $total = Decimal::add($total, $sale['amount']);
            $count += $sale['count'];
            if ($by === 'ai') {
                // Las claves de los agentes, una vez (un agente ya borrado del todo no se cuenta aparte).
                $keys ??= DB::table('ai_agents')->where('workspace_id', $workspace->id)->pluck('key', 'id')->map(fn ($v) => (string) $v)->all();
                $key = $sale['agent'] === null ? AgentProfile::MAIN : ($keys[$sale['agent']] ?? null);
                if ($key !== null) {
                    $agents[$key] = self::plus($agents[$key] ?? null, $sale['amount'], $sale['count']);
                }
            }
        }

        return [
            'currency' => (string) ($workspace->currency ?: 'COP'),
            'from' => $from->toDateString(),
            'to' => $to->subSecond()->toDateString(),
            'total' => $total,
            'orders' => $count,
            'ai' => $parts['ai'],
            'team' => $parts['team'],
            'leads' => $parts['leads'],
            'agents' => $agents,
            'store_total' => $store,
            'share_pct' => (float) $store > 0 ? round((float) $total / (float) $store * 100, 1) : 0.0,
            'window_days' => self::clickDays($workspace),
        ];
    }

    /**
     * El dinero generado del periodo en las partes que el dueño reconoce (0.29.0, R2, «Tu dinero del mes» del Inicio):
     * lo que cerró la IA, el equipo y los clientes ganados por un chat (`ai`, `team`, `leads`: la cifra de
     * `fromConversations`), las automatizaciones (`flows`), las campañas (`campaigns`) y lo demás (`other`: referidos,
     * afiliados, captación en el sitio, carritos restaurados, mensajes sueltos, formularios, citas y cotizaciones). Cada
     * venta una sola vez con la regla de `sales()`: la suma de las partes es el total de `forWorkspace`.
     *
     * `other_modules` (0.59.0) reparte «lo demás» por módulo (formularios, citas, cotizador, referidos…), de mayor a
     * menor: en un negocio de servicios casi todo cae ahí y «Lo demás» solo no le dice nada al dueño.
     *
     * @return array{total: string, orders: int, parts: array<string, array{revenue: string, orders: int}>, other_modules: list<array{key: string, revenue: string, orders: int}>}
     */
    public function parts(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $parts = array_fill_keys(self::PARTS, ['revenue' => '0.00', 'orders' => 0]);
        $other = [];
        $total = '0.00';
        $count = 0;
        foreach ($this->sales($workspace, $from, $to) as $sale) {
            $part = self::partOf($sale['module'], $sale['conversation']);
            if ($part === null) {
                continue;
            }
            $parts[$part] = self::plus($parts[$part], $sale['amount'], $sale['count']);
            if ($part === 'other') {
                $module = (string) $sale['module'];
                $other[$module] = self::plus($other[$module] ?? null, $sale['amount'], $sale['count']);
            }
            $total = Decimal::add($total, $sale['amount']);
            $count += $sale['count'];
        }
        $modules = [];
        foreach ($other as $key => $row) {
            $modules[] = ['key' => $key] + $row;
        }
        usort($modules, fn (array $a, array $b) => BigDecimal::of($b['revenue'])->compareTo(BigDecimal::of($a['revenue'])) ?: strcmp($a['key'], $b['key']));

        return ['total' => $total, 'orders' => $count, 'parts' => $parts, 'other_modules' => $modules];
    }

    /**
     * `parts()` como lo muestran el Inicio y el tablero de Ventas (0.84.0): primero lo de los chats junto (`chats`, la cifra de
     * `fromConversations`, con la IA, el equipo y los clientes ganados por un chat), después las automatizaciones, las campañas
     * y lo demás, con lo demás por módulo (`other.modules`, 0.59.0). La suma es `total`.
     *
     * @param  array{parts: array<string, array{revenue: string, orders: int}>, other_modules?: list<array{key: string, revenue: string, orders: int}>}  $p
     * @return array{chats: array{revenue: string, orders: int, ai: array{revenue: string, orders: int}, team: array{revenue: string, orders: int}, leads: array{revenue: string, orders: int}},
     *     flows: array{revenue: string, orders: int}, campaigns: array{revenue: string, orders: int}, other: array{revenue: string, orders: int, modules: list<array{key: string, revenue: string, orders: int}>}}
     */
    public static function shown(array $p): array
    {
        $parts = $p['parts'];
        $chats = ['revenue' => '0.00', 'orders' => 0];
        foreach (['ai', 'team', 'leads'] as $key) {
            $chats = ['revenue' => Decimal::add($chats['revenue'], $parts[$key]['revenue']), 'orders' => $chats['orders'] + $parts[$key]['orders']];
        }

        return [
            'chats' => $chats + ['ai' => $parts['ai'], 'team' => $parts['team'], 'leads' => $parts['leads']],
            'flows' => $parts['flows'],
            'campaigns' => $parts['campaigns'],
            'other' => $parts['other'] + ['modules' => $p['other_modules'] ?? []],
        ];
    }

    /** Las capas de la gráfica del dinero generado (0.61.0): los chats juntos (la IA, el equipo y los leads), las automatizaciones, las campañas y lo demás. */
    public const SERIES_PARTS = ['chats', 'flows', 'campaigns', 'other'];

    /**
     * El dinero generado partido por periodo y por capa (0.61.0, Resultados): una fila por cada clave de `$buckets`
     * (`Period::buckets()`: el día, el lunes de la semana o el primer día del mes, en la zona `$timezone`) con el total,
     * las ventas y lo de cada capa de `SERIES_PARTS`. Misma regla que `forWorkspace` y `parts` (cada venta una sola vez y
     * solo las que explica un módulo): la suma de las filas es el total del periodo y la de las capas, el de cada fila.
     *
     * @param  list<string>  $buckets
     * @return list<array{date: string, total: string, orders: int, chats: string, flows: string, campaigns: string, other: string}>
     */
    public function series(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to, string $granularity, string $timezone, array $buckets): array
    {
        $rows = [];
        foreach ($buckets as $bucket) {
            $rows[$bucket] = ['date' => $bucket, 'total' => '0.00', 'orders' => 0, 'chats' => '0.00', 'flows' => '0.00', 'campaigns' => '0.00', 'other' => '0.00'];
        }
        $tz = in_array($timezone, timezone_identifiers_list(), true) ? $timezone : 'UTC';
        foreach ($this->sales($workspace, $from, $to) as $sale) {
            $part = self::partOf($sale['module'], $sale['conversation']);
            if ($part === null || $sale['at'] === null) {
                continue;
            }
            $local = CarbonImmutable::parse($sale['at'])->setTimezone($tz);
            $key = match ($granularity) {
                'week' => $local->startOfWeek(CarbonImmutable::MONDAY)->toDateString(),
                'month' => $local->startOfMonth()->toDateString(),
                default => $local->toDateString(),
            };
            if (! isset($rows[$key])) {
                continue;
            }
            $layer = in_array($part, ['flows', 'campaigns', 'other'], true) ? $part : 'chats';
            $rows[$key]['total'] = Decimal::add($rows[$key]['total'], $sale['amount']);
            $rows[$key]['orders'] += $sale['count'];
            $rows[$key][$layer] = Decimal::add($rows[$key][$layer], $sale['amount']);
        }

        return array_values($rows);
    }

    /** La parte de `parts()` de una venta: la del chat si salió de uno, si no la de su módulo (null si ninguno la explica). */
    public static function partOf(?string $module, ?string $conversation): ?string
    {
        if ($module === null || ! in_array($module, self::MODULES, true)) {
            return null;
        }

        return $conversation ?? match ($module) {
            'flows' => 'flows',
            'campaigns' => 'campaigns',
            default => 'other',
        };
    }

    /** Por dónde llegó cada venta de un negocio de servicios (`servicesSplit`), en el orden en que se muestra; `other` no la trajo la plataforma. */
    public const SERVICE_GROUPS = ['chats', 'forms', 'ads', 'bookings', 'quotes', 'charges', 'other'];

    /**
     * Lo ganado por un negocio de servicios por donde llegó (0.84.0, R6): los leads ganados y los cobros por enlace del
     * periodo —los pedidos van en el bloque de la tienda—, con la misma regla de `parts()`: lo de un chat (la IA, el equipo
     * y los clientes ganados por un chat) es `chats`; lo demás, el módulo que lo captó (en un lead que ganó un pago, el del lead); y
     * lo que nadie de la plataforma trajo (a mano, por la API o un paquete que anotó el equipo), `other`. Todo menos `other` suma lo
     * generado con esas ventas.
     *
     * @return array{count: int, platform: string, groups: array<string, array{count: int, value: string}>}
     */
    public function servicesSplit(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $groups = array_fill_keys(self::SERVICE_GROUPS, ['count' => 0, 'value' => '0.00']);
        $count = 0;
        $platform = '0.00';
        foreach ($this->sales($workspace, $from, $to) as $sale) {
            if ($sale['kind'] === 'order') {
                continue;
            }
            $part = self::partOf($sale['module'], $sale['conversation']);
            $group = match (true) {
                $part === null => 'other',
                in_array($part, ['ai', 'team', 'leads'], true) => 'chats',
                // Un cobro sin lead que mandó el equipo desde el embudo, o una cotización pagada en su página (0.92.0): no llegó por un formulario.
                $sale['module'] === 'leads' && $sale['kind'] === 'charge' && ! str_starts_with($sale['deal'], 'lead:') => 'charges',
                $sale['module'] === 'leads' => $sale['channel'] === 'ads' ? 'ads' : 'forms',
                $sale['module'] === 'bookings' => 'bookings',
                $sale['module'] === 'quotes' => 'quotes',
                default => 'charges',
            };
            $groups[$group] = ['count' => $groups[$group]['count'] + $sale['count'], 'value' => Decimal::add($groups[$group]['value'], $sale['amount'])];
            $count += $sale['count'];
            if ($group !== 'other') {
                $platform = Decimal::add($platform, $sale['amount']);
            }
        }

        return ['count' => $count, 'platform' => $platform, 'groups' => $groups];
    }

    /**
     * Lo que vendió la IA en el periodo, todos los agentes o uno (`$agent`: su clave o `main`), con la regla de
     * `fromConversations`: la misma cifra del Inicio, del estudio y de la bandeja (0.26.1, E10).
     *
     * @return array{revenue: string, orders: int}
     */
    public function aiSales(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to, ?string $agent = null): array
    {
        $sales = $this->fromConversations($workspace, $from, $to);

        return $agent === null ? $sales['ai'] : ($sales['agents'][$agent] ?? ['revenue' => '0.00', 'orders' => 0]);
    }

    /**
     * Las ventas que forman una cifra del Inicio (0.15.0, «abrir cada número»): las de conversaciones (`conversations`,
     * o solo las de la IA `ai` o del equipo `team`), todo el dinero generado (`generated`) o una parte de `parts()`
     * (`flows`, `campaigns`, `other`; 0.29.0), de la más reciente a la más vieja, hasta `limit`. Cada una dice qué la explica (`by`: ai | team | leads, o el módulo) y de quién es.
     * `sales` (0.76.0) da todas las ventas del negocio, las que forman `store_total` (`by` = `direct` si la plataforma no ayudó).
     *
     * `message` es el ID interno del mensaje que se atribuyó el pedido (las métricas de la bandeja lo reparten por persona).
     * `module` y `source` (0.34.0, A7) dicen qué la explica en `bySource`: con ellos StrategyResults sabe de qué estrategia es.
     *
     * Lo que se pagó por partes en el periodo sale una vez, con la suma y la fecha del primer pago (0.85.0): así las filas son tantas
     * como dice la cifra. Para tener cada pago en su fecha, `payments`.
     *
     * @param  (callable(ListedSale): bool)|null  $only  para quedarse con algunos pagos (`StrategyResults`)
     * @return array{rows: list<ListedSale>, total: int}
     */
    public function listSales(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to, string $scope, int $limit = 100, ?callable $only = null): array
    {
        $deals = [];
        foreach ($this->payments($workspace, $from, $to, $scope) as $row) {
            if ($only !== null && ! $only($row)) {
                continue;
            }
            $deal = $row['deal'];
            $deals[$deal] = isset($deals[$deal])
                ? ['amount' => Decimal::add($deals[$deal]['amount'], $row['amount']), 'count' => $deals[$deal]['count'] + $row['count']] + $deals[$deal]
                : $row;
        }
        $rows = array_values($deals);
        usort($rows, fn (array $a, array $b) => strcmp((string) $b['at'], (string) $a['at']));

        return ['rows' => array_slice($rows, 0, max(1, $limit)), 'total' => count($rows)];
    }

    /**
     * Las ventas de `listSales` sin juntar lo que se pagó por partes (0.85.0): una fila por pago, en su fecha. `count` es 1 en el
     * primero de cada venta y 0 en los demás.
     *
     * @return \Generator<int, ListedSale>
     */
    public function payments(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to, string $scope): \Generator
    {
        foreach ($this->sales($workspace, $from, $to) as $sale) {
            $by = match ($scope) {
                'sales' => $sale['module'] ?? 'direct',
                'generated' => $sale['module'],
                'conversations' => $sale['conversation'],
                'flows', 'campaigns', 'other' => self::partOf($sale['module'], $sale['conversation']) === $scope ? $sale['module'] : null,
                default => $sale['conversation'] === $scope ? $scope : null,
            };
            if ($by === null) {
                continue;
            }
            yield ['kind' => $sale['kind'], 'id' => $sale['id'], 'number' => $sale['number'], 'amount' => $sale['amount'], 'at' => $sale['at'], 'by' => $by,
                'contact_id' => $sale['contact_id'], 'message' => $sale['message'], 'module' => $sale['module'], 'source' => $sale['source'],
                'deal' => $sale['deal'], 'count' => $sale['count']];
        }
    }

    /**
     * Cada venta que generó la plataforma en el periodo, una por una y sin armar la lista en memoria: con ella
     * `StrategyResults` decide de qué estrategia es (0.84.0). Lo que se paga por partes sale un pago a la vez (`count`, 0.85.0).
     *
     * @return \Generator<int, array{kind: string, id: string, at: string|null, amount: string, module: string, source: string|null, conversation: string|null, contact_id: string|null, count: int}>
     */
    public function generated(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): \Generator
    {
        foreach ($this->sales($workspace, $from, $to) as $sale) {
            if ($sale['module'] !== null) {
                yield ['kind' => $sale['kind'], 'id' => $sale['id'], 'at' => $sale['at'], 'amount' => $sale['amount'], 'module' => $sale['module'], 'source' => $sale['source'],
                    'conversation' => $sale['conversation'], 'contact_id' => $sale['contact_id'], 'count' => $sale['count']];
            }
        }
    }

    /** La ventana de atribución por clic del espacio de trabajo, en días (la misma de MessageAttributor). */
    public static function clickDays(Workspace $workspace): int
    {
        $settings = (array) $workspace->setting('attribution', []);

        return max(1, (int) ($settings['click_days'] ?? self::DEFAULT_CLICK_DAYS));
    }

    /*
     * Las tres partes de «Ventas» (0.76.0), por la fecha en que entró el dinero: de aquí salen el dinero generado de esta
     * clase y las métricas de ventas de la capa semántica (`MetricQueryRunner`), así el porcentaje siempre sale de la
     * cifra que se muestra. Cada venta está en una sola parte.
     */

    /** Los pedidos pagados en el periodo (por fecha de pago), sin cancelados, fallidos ni reembolsados. */
    public static function paidOrders(string $workspaceId, CarbonImmutable $from, CarbonImmutable $to, string $alias = 'orders'): Builder
    {
        return DB::table('orders as '.$alias)->where($alias.'.workspace_id', $workspaceId)->where($alias.'.is_paid', true)
            ->whereNotIn($alias.'.status', self::NOT_SALES)
            ->where($alias.'.paid_at', '>=', $from->utc())->where($alias.'.paid_at', '<', $to->utc());
    }

    /**
     * Los leads que ganó el equipo en el periodo: cuentan con su valor. El que ganó un pedido pagado (0.41.0, `won_order_id`) ya
     * cuenta como ese pedido, y el que ganó un pago (0.85.0, `won_by_payment`), con lo que ha pagado (`linkCharges`).
     */
    public static function wonLeads(string $workspaceId, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return BroughtLeads::wonHere(DB::table('leads')->where('workspace_id', $workspaceId)->whereNull('won_order_id')->where('won_by_payment', false)
            ->where('won_at', '>=', $from->utc())->where('won_at', '<', $to->utc()));
    }

    /**
     * Los cobros del periodo que cuentan con lo que se pagó, en su fecha: los de alguien sin lead abierto o cuyo lead ya se ganó con
     * un pedido (0.51.0, `counts_in = charge`), la cita de alguien que ya tenía otro lead (0.79.0) y los de un lead que ganó un pago
     * (0.85.0). Si ese lead vuelve a una etapa abierta, se pierde o se borra, el dinero entró igual y cuentan lo mismo (0.84.0). Solo
     * quedan por fuera los de un lead que ganó el equipo, que ya cuenta con su valor.
     */
    public static function linkCharges(string $workspaceId, CarbonImmutable $from, CarbonImmutable $to, string $alias = 'payment_links'): Builder
    {
        return DB::table('payment_links as '.$alias)->where($alias.'.workspace_id', $workspaceId)->where($alias.'.status', 'paid')
            ->whereNotNull($alias.'.counts_in')
            ->where(fn (Builder $q) => $q->where($alias.'.counts_in', 'charge')->orWhereNotExists(fn (Builder $won) => $won->from('leads as cl')->whereColumn('cl.id', $alias.'.lead_id')
                ->whereColumn('cl.workspace_id', $alias.'.workspace_id')->whereNotNull('cl.won_at')->whereNull('cl.won_order_id')->where('cl.won_by_payment', false)
                ->tap(fn (Builder $here) => BroughtLeads::wonHere($here, 'cl'))))
            ->where($alias.'.paid_at', '>=', $from->utc())->where($alias.'.paid_at', '<', $to->utc());
    }

    /**
     * Cada venta del periodo (pedidos pagados, leads ganados y cobros por enlace) con el módulo que la explica (null si ninguno), el canal
     * por el que llegó (`byChannel`), en flujos, campañas y widgets el ID interno de esa fuente (en recomendaciones el tipo
     * y en banners el ID interno del banner), si salió de una
     * conversación (`conversation`: ai | team | leads, o null) y, en las de la IA, el agente (`agent`: el ID interno del
     * agente del último turno con ese carrito o del turno que envió el mensaje de la IA; null = el principal, 0.23.0) y el
     * mensaje que se atribuyó el pedido (`message`, su ID interno). `deal` es la venta de la que hace parte y `count`, si es su primer
     * pago del periodo (0.85.0).
     *
     * @return \Generator<int, SaleRow>
     */
    private function sales(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): \Generator
    {
        // En una petición de lectura (RequestMemo) la lista del mismo periodo se arma una vez: el Inicio y Resultados la
        // piden varias veces. Solo se guarda una lista de hasta MEMO_MAX_ROWS ventas; fuera de una petición de lectura
        // (jobs, comandos) se calcula siempre y sale por partes, como antes.
        $memo = RequestMemo::current();
        $key = $workspace->id.'|'.$from->utc()->format('Y-m-d H:i:s').'|'.$to->utc()->format('Y-m-d H:i:s');
        if ($memo->has(self::MEMO_BUCKET, $key)) {
            /** @var list<SaleRow> $saved */
            $saved = $memo->get(self::MEMO_BUCKET, $key);
            yield from $saved;

            return;
        }
        $collect = $memo->enabled() ? [] : null;
        foreach ($this->computeSales($workspace, $from, $to) as $sale) {
            if ($collect !== null) {
                $collect[] = $sale;
                if (count($collect) > self::MEMO_MAX_ROWS) {
                    $collect = null;
                }
            }
            yield $sale;
        }
        if ($collect !== null) {
            $memo->put(self::MEMO_BUCKET, $key, $collect, self::MEMO_MAX_KEYS);
        }
    }

    /** @return \Generator<int, SaleRow> */
    private function computeSales(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): \Generator
    {
        $ws = $workspace->id;
        $rows = self::paidOrders($ws, $from, $to, 'o')
            ->leftJoin('messages as m', 'm.id', '=', 'o.attributed_message_id')
            ->get(['o.id', 'o.number', 'o.contact_id', 'o.paid_at', 'o.total_ws', 'o.attributed_affiliate_id', 'o.attributed_referral_id', 'o.attributed_flow_id', 'o.attributed_campaign_id',
                'o.attributed_widget_id', 'o.attributed_message_id', 'o.attributed_reco_kind', 'o.attributed_banner_id', 'm.source_type as msg_source', 'm.channel as msg_channel']);
        // Solo los carritos de los pedidos del periodo (antes se leían todos los del espacio de trabajo en cada llamada).
        [$agentOrders, $recovered, $agentChannels] = self::cartsOf($ws, array_values($rows->map(fn ($r) => (string) $r->id)->all()));
        // Los mensajes de la bandeja que escribió la IA (0.26.1): un pedido por su enlace lo cerró la IA, no el equipo.
        $aiMessages = self::aiMessages($ws, array_values($rows->filter(fn ($r) => $r->attributed_message_id !== null && $r->msg_source === 'inbox')
            ->map(fn ($r) => (string) $r->attributed_message_id)->unique()->all()));
        // El pedido que pagó un lead ganado antes a mano (0.76.0) sigue siendo la venta de ese lead si nada más la explica.
        $handWon = DB::table('leads as l')->join('orders as o', 'o.id', '=', 'l.won_order_id')->where('l.workspace_id', $ws)
            ->where('o.paid_at', '>=', $from->utc())->where('o.paid_at', '<', $to->utc())->whereColumn('l.won_at', '<', 'o.paid_at')
            ->pluck('l.origin', 'l.won_order_id')->map(fn ($origin) => (string) $origin)->all();
        foreach ($rows as $r) {
            $message = $r->attributed_message_id !== null ? (string) $r->attributed_message_id : null;
            $byAiMessage = $message !== null && $r->msg_source === 'inbox' && isset($aiMessages[$message]);
            $key = match (true) {
                $r->attributed_affiliate_id !== null => 'affiliates',
                $r->attributed_referral_id !== null => 'referrals',
                $r->attributed_flow_id !== null => 'flows',
                $r->attributed_campaign_id !== null => 'campaigns',
                isset($agentOrders[(string) $r->id]) || $byAiMessage => 'ai_agent',
                $r->attributed_message_id !== null && $r->msg_source === 'inbox' => 'inbox',
                $r->attributed_widget_id !== null => 'widgets',
                isset($recovered[(string) $r->id]) => 'recovered_carts',
                $r->attributed_message_id !== null => 'messages',
                $r->attributed_reco_kind !== null => 'recommendations',
                $r->attributed_banner_id !== null => 'banners',
                default => null,
            };
            $source = match ($key) {
                'flows' => (string) $r->attributed_flow_id,
                'campaigns' => (string) $r->attributed_campaign_id,
                'widgets' => (string) $r->attributed_widget_id,
                'recommendations' => (string) $r->attributed_reco_kind,
                'banners' => (string) $r->attributed_banner_id,
                default => null,
            };
            $channel = match ($key) {
                'affiliates', 'referrals' => 'referrals',
                'ai_agent' => self::MESSAGE_CHANNELS[$agentChannels[(string) $r->id] ?? (string) ($r->msg_channel ?? '')] ?? 'other',
                'widgets', 'recovered_carts', 'recommendations', 'banners' => 'web',
                default => self::MESSAGE_CHANNELS[(string) ($r->msg_channel ?? '')] ?? 'other',
            };
            $origin = $key === null ? ($handWon[(string) $r->id] ?? null) : null;
            if ($origin !== null) {
                [$key, $channel] = [self::LEAD_ORIGINS[$origin] ?? null, self::LEAD_CHANNELS[$origin] ?? 'other'];
            }
            yield ['kind' => 'order', 'id' => (string) $r->id, 'number' => $r->number !== null ? (string) $r->number : null,
                'contact_id' => $r->contact_id !== null ? (string) $r->contact_id : null, 'at' => self::iso($r->paid_at),
                'amount' => Decimal::of((string) ($r->total_ws ?? '0')), 'module' => $key, 'source' => $source, 'channel' => $channel,
                'conversation' => match ($key) {
                    'ai_agent' => 'ai', 'inbox' => 'team', default => $origin !== null && in_array($origin, self::CHAT_ORIGINS, true) ? 'leads' : null,
                },
                'agent' => $key === 'ai_agent' ? self::nonEmpty($agentOrders[(string) $r->id] ?? ($byAiMessage ? $aiMessages[(string) $message] : null)) : null,
                'message' => $message, 'deal' => 'order:'.$r->id, 'count' => 1];
        }

        $won = self::wonLeads($ws, $from, $to)->get(['id', 'contact_id', 'won_at', 'origin', 'value_ws']);
        // El saldo de una cita (0.82.0) es de quien consiguió la reserva: toma el chat y el autor de su anticipo (`d`).
        $charges = self::linkCharges($ws, $from, $to, 'p')
            ->leftJoin('appointments as ap', fn ($j) => $j->on('ap.workspace_id', '=', 'p.workspace_id')->on('ap.id', '=', 'p.balance_for'))
            ->leftJoin('payment_links as d', fn ($j) => $j->on('d.workspace_id', '=', 'p.workspace_id')->on('d.id', '=', 'ap.payment_link_id'))
            ->leftJoin('conversations as c', 'c.id', '=', DB::raw('IF(p.balance_for IS NULL, p.conversation_id, d.conversation_id)'))
            ->leftJoin('channel_accounts as a', 'a.id', '=', 'c.channel_account_id')
            ->leftJoin('leads as l', fn ($j) => $j->on('l.workspace_id', '=', 'p.workspace_id')->on('l.id', '=', 'p.lead_id'))
            ->orderBy('p.paid_at')->orderBy('p.id')
            ->get(['p.id', 'p.contact_id', 'p.paid_at', 'p.paid_amount', 'p.amount', 'p.created_via', 'p.package_purchase_id', 'p.provider', 'p.counts_in', 'p.lead_id', 'p.booking_id', 'p.balance_for', 'p.sales_quote_id',
                'l.origin as lead_origin', 'a.channel', 'c.ai_agent_id',
                DB::raw('IF(p.balance_for IS NULL, p.conversation_id, d.conversation_id) AS conversation_id'), DB::raw('IF(p.balance_for IS NULL, p.created_by, d.created_by) AS created_by'),
                DB::raw('IF(p.balance_for IS NULL, p.message_id, d.message_id) AS message_id')]);
        $chats = self::leadChats($ws, array_values(array_unique([
            ...$won->map(fn ($l) => (string) $l->id)->all(),
            ...$charges->filter(fn ($c) => $c->counts_in === 'lead' && $c->lead_origin !== null)->map(fn ($c) => (string) $c->lead_id)->all(),
        ])));
        foreach ($won as $lead) {
            yield ['kind' => 'lead', 'id' => (string) $lead->id, 'number' => null, 'contact_id' => $lead->contact_id !== null ? (string) $lead->contact_id : null,
                'at' => self::iso($lead->won_at), 'amount' => Decimal::of((string) ($lead->value_ws ?? '0')), 'source' => null, 'message' => null,
                'deal' => 'lead:'.$lead->id, 'count' => 1] + self::leadSale((string) $lead->origin, $chats[(string) $lead->id] ?? null);
        }

        $deals = [];
        foreach ($charges as $charge) {
            $deal = match (true) {
                $charge->counts_in === 'lead' => 'lead:'.($charge->lead_id ?? $charge->id),
                // El anticipo y el saldo de una cita son la misma venta (`booking_id` es también el de la cita).
                $charge->balance_for !== null || $charge->booking_id !== null => 'visit:'.($charge->balance_for ?? $charge->booking_id),
                // El anticipo de una cotización y lo que faltaba (0.92.0), también.
                $charge->sales_quote_id !== null => 'quote:'.$charge->sales_quote_id,
                default => 'charge:'.$charge->id,
            };
            $row = ['kind' => 'charge', 'id' => (string) $charge->id, 'number' => null, 'contact_id' => $charge->contact_id !== null ? (string) $charge->contact_id : null,
                'at' => self::iso($charge->paid_at), 'amount' => Decimal::of((string) ($charge->paid_amount ?? $charge->amount ?? '0')), 'source' => null,
                'message' => $charge->message_id !== null ? (string) $charge->message_id : null, 'deal' => $deal, 'count' => isset($deals[$deal]) ? 0 : 1];
            $deals[$deal] = true;
            if ($charge->counts_in === 'lead' && $charge->lead_origin !== null) {
                yield $row + self::leadSale((string) $charge->lead_origin, $chats[(string) $charge->lead_id] ?? null);

                continue;
            }
            $booking = $charge->created_via === 'booking' || $charge->package_purchase_id !== null;
            $byAi = $booking && $charge->conversation_id !== null && $charge->created_by === null && $charge->created_via !== 'api';
            // Un paquete que el equipo registró a mano se vendió por fuera (0.83.0): es una venta, pero no la generó la plataforma. Lo
            // que anotó en un lead (0.85.0) es de quien trajo ese lead.
            $byHand = $charge->provider === PaymentLink::MANUAL && ($charge->package_purchase_id !== null || $charge->created_via === 'lead');
            yield $row + [
                'module' => match (true) {
                    $byHand => $charge->package_purchase_id === null ? (self::LEAD_ORIGINS[(string) $charge->lead_origin] ?? null) : null,
                    $booking => 'bookings', $charge->created_via === 'lead' => 'leads',
                    // La que pagaron en su página sin que saliera de un chat: la mandó el equipo desde el embudo o el perfil.
                    $charge->sales_quote_id !== null && $charge->conversation_id === null => 'leads', default => 'inbox'
                },
                'channel' => $booking && ! $byHand && $charge->conversation_id === null ? 'web' : (self::MESSAGE_CHANNELS[(string) ($charge->channel ?? '')] ?? 'other'),
                'conversation' => match (true) {
                    $charge->conversation_id === null => null, $byAi => 'ai', default => 'team'
                },
                'agent' => $byAi ? self::nonEmpty((string) $charge->ai_agent_id) : null];
        }
    }

    /**
     * De dónde salió la venta de un lead: el módulo que lo captó y su canal, si la cerró un chat y el agente que la vendió. Vale para
     * el que ganó el equipo y para cada pago del que ganó un pago (0.85.0).
     *
     * @param  array{channel: string|null, booked_by: string|null, agent: string|null}|null  $chat  lo que se le cobró por un chat (`leadChats`)
     * @return array{module: string|null, channel: string, conversation: string|null, agent: string|null}
     */
    private static function leadSale(string $origin, ?array $chat): array
    {
        $module = self::LEAD_ORIGINS[$origin] ?? null;
        $conversation = match (true) {
            $chat !== null && $chat['booked_by'] !== null => $chat['booked_by'],
            $chat !== null || in_array($origin, self::CHAT_ORIGINS, true) => 'leads',
            default => null,
        };

        return [
            // Uno creado a mano que se cobró por un chat lo vendió ese chat (0.85.0): contaba en las conversaciones y no en lo generado.
            'module' => $module ?? ($conversation === null ? null : ($conversation === 'leads' ? 'leads' : 'bookings')),
            'channel' => self::LEAD_CHANNELS[$origin] ?? self::MESSAGE_CHANNELS[(string) ($chat['channel'] ?? '')] ?? 'other',
            'conversation' => $conversation,
            'agent' => $conversation === 'ai' ? self::nonEmpty($chat['agent'] ?? null) : null,
        ];
    }

    /**
     * De estos leads, los que pagaron algo que se les cobró por un chat (0.51.0): el canal de ese chat y, si fue una cita o un
     * paquete (0.79.0), quién lo vendió: la IA si lo apartó ella, el equipo si lo inició un asesor. El saldo no lo cambia: la venta es
     * de quien consiguió la reserva (0.82.0).
     *
     * @param  list<string>  $leadIds
     * @return array<string, array{channel: string|null, booked_by: string|null, agent: string|null}>
     */
    private static function leadChats(string $workspaceId, array $leadIds): array
    {
        $out = [];
        foreach (array_chunk($leadIds, self::CHUNK) as $chunk) {
            $links = DB::table('payment_links as p')->leftJoin('conversations as c', 'c.id', '=', 'p.conversation_id')
                ->leftJoin('channel_accounts as a', 'a.id', '=', 'c.channel_account_id')
                ->where('p.workspace_id', $workspaceId)->where('p.status', 'paid')->whereNotNull('p.conversation_id')->where('p.kind', '!=', PaymentLink::BALANCE)
                ->whereIn('p.lead_id', $chunk)->orderBy('p.paid_at')->orderBy('p.id')
                ->get(['p.lead_id', 'p.created_via', 'p.created_by', 'p.package_purchase_id', 'c.id as chat', 'c.ai_agent_id', 'a.channel']);
            foreach ($links as $link) {
                $lead = (string) $link->lead_id;
                $out[$lead] ??= ['channel' => $link->channel !== null ? (string) $link->channel : null, 'booked_by' => null, 'agent' => null];
                // Un paquete de sesiones (0.83.0) también es de la agenda, lo mande quien lo mande.
                if ($link->chat !== null && $out[$lead]['booked_by'] === null && ($link->created_via === 'booking' || $link->package_purchase_id !== null)) {
                    $out[$lead]['booked_by'] = $link->created_by === null ? 'ai' : 'team';
                    $out[$lead]['agent'] = $link->ai_agent_id !== null ? (string) $link->ai_agent_id : null;
                }
            }
        }

        return $out;
    }

    /**
     * Los carritos de estos pedidos: el pedido de un carrito que armó la IA → el agente del último turno con ese carrito
     * ('' = el principal), y los pedidos que recuperó un carrito. El pedido de un carrito es `COALESCE(recovered_order_id,
     * order_id)`, como siempre; ahora se busca solo para los pedidos dados (índices `carts (workspace_id, order_id)`,
     * `(workspace_id, recovered_order_id)` y `ai_agent_turns (workspace_id, cart_id)`). El tercero es el canal del chat donde
     * la IA armó el carrito (`channel_accounts.channel`), por pedido.
     *
     * @param  list<string>  $orderIds
     * @return array{0: array<string, string>, 1: array<string, int>, 2: array<string, string>}
     */
    private static function cartsOf(string $workspaceId, array $orderIds): array
    {
        $wanted = array_flip($orderIds);
        $cartOrder = [];
        $recovered = [];
        foreach (array_chunk($orderIds, self::CHUNK) as $chunk) {
            foreach (['recovered_order_id', 'order_id'] as $column) {
                foreach (DB::table('carts')->where('workspace_id', $workspaceId)->whereIn($column, $chunk)->get(['id', 'order_id', 'recovered_order_id']) as $cart) {
                    $oid = (string) ($cart->recovered_order_id ?? $cart->order_id);
                    if ($cart->recovered_order_id !== null) {
                        $recovered[(string) $cart->recovered_order_id] = 1;
                    }
                    if (isset($wanted[$oid])) {
                        $cartOrder[(string) $cart->id] = $oid;
                    }
                }
            }
        }
        // El último turno de cada carrito en dos pasos por índice (`(workspace_id, cart_id)` y la clave primaria): unir la
        // subconsulta agrupada con la tabla hacía que MariaDB recorriera todos los turnos del espacio de trabajo.
        $turns = [];
        foreach (array_chunk(array_keys($cartOrder), self::CHUNK) as $chunk) {
            $turnIds = DB::table('ai_agent_turns')->where('workspace_id', $workspaceId)->whereIn('cart_id', $chunk)
                ->groupBy('cart_id')->selectRaw('MAX(id) AS turn_id')->pluck('turn_id')->all();
            foreach (DB::table('ai_agent_turns')->where('workspace_id', $workspaceId)->whereIn('id', $turnIds)->get(['id', 'cart_id', 'ai_agent_id', 'conversation_id']) as $turn) {
                $turns[(string) $turn->id] = $turn;
            }
        }
        // En el orden de los turnos, como antes: si dos carritos van al mismo pedido, gana el turno más reciente.
        ksort($turns, SORT_STRING);
        $agentOrders = [];
        $agentChats = [];
        foreach ($turns as $turn) {
            $agentOrders[$cartOrder[(string) $turn->cart_id]] = (string) ($turn->ai_agent_id ?? '');
            $agentChats[$cartOrder[(string) $turn->cart_id]] = (string) ($turn->conversation_id ?? '');
        }
        $channels = [];
        foreach (array_chunk(array_values(array_unique(array_filter($agentChats))), self::CHUNK) as $chunk) {
            $channels += DB::table('conversations as c')->join('channel_accounts as a', fn ($j) => $j->on('a.id', '=', 'c.channel_account_id')->on('a.workspace_id', '=', 'c.workspace_id'))
                ->where('c.workspace_id', $workspaceId)->whereIn('c.id', $chunk)->pluck('a.channel', 'c.id')->map(fn ($channel) => (string) $channel)->all();
        }
        $agentChannels = array_filter(array_map(fn (string $chat) => $channels[$chat] ?? '', $agentChats), fn (string $channel) => $channel !== '');
        $recovered = array_intersect_key($recovered, $wanted);

        return [$agentOrders, $recovered, $agentChannels];
    }

    /**
     * De estos mensajes, los que escribió la IA (el evento `message` con actor `ai` del chat, o el `reply_message_id` de
     * un turno), con el agente que lo envió ('' = el principal o no se sabe).
     *
     * @param  list<string>  $ids  IDs internos de mensajes
     * @return array<string, string>
     */
    private static function aiMessages(string $workspaceId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $public = [];
            foreach ($chunk as $id) {
                $public[PrefixedId::encode(Message::ID_PREFIX, $id)] = $id;
            }
            foreach (DB::table('conversation_events')->where('workspace_id', $workspaceId)->where('kind', 'message')->where('actor', 'ai')
                ->whereIn('message_id', array_keys($public))->pluck('message_id') as $messageId) {
                $id = $public[(string) $messageId] ?? null;
                if ($id !== null) {
                    $out[$id] = '';
                }
            }
            foreach (DB::table('ai_agent_turns')->where('workspace_id', $workspaceId)->whereIn('reply_message_id', $chunk)->get(['reply_message_id', 'ai_agent_id']) as $turn) {
                $out[(string) $turn->reply_message_id] = (string) ($turn->ai_agent_id ?? '');
            }
        }

        return $out;
    }

    private static function nonEmpty(?string $value): ?string
    {
        return $value === null || $value === '' ? null : $value;
    }

    private static function iso(mixed $value): ?string
    {
        return $value !== null ? CarbonImmutable::parse((string) $value, 'UTC')->toIso8601String() : null;
    }

    /**
     * @param  array{revenue: string, orders: int}|null  $sum
     * @return array{revenue: string, orders: int}
     */
    private static function plus(?array $sum, string $amount, int $count = 1): array
    {
        return $sum === null ? ['revenue' => $amount, 'orders' => $count] : ['revenue' => Decimal::add($sum['revenue'], $amount), 'orders' => $sum['orders'] + $count];
    }

    /**
     * El mes calendario en la zona horaria del espacio de trabajo.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function month(Workspace $workspace, ?CarbonImmutable $anyDayOfMonth = null): array
    {
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        $day = ($anyDayOfMonth ?? CarbonImmutable::now($tz))->setTimezone($tz);
        $from = $day->startOfMonth();

        return [$from, $from->addMonth()];
    }

    /**
     * El mismo tramo del mes anterior (0.26.1): el 10 de diciembre a las 14:37, del 1 de noviembre al 10 de noviembre a
     * las 14:00. Comparar el mes en curso con el mes anterior completo lo daba siempre en rojo a mitad de mes. Se corta en
     * la hora cerrada (así la consulta se guarda en la caché una hora) y nunca pasa del final de ese mes (el 31 de marzo
     * se compara con todo febrero). `from` incluido y `to` excluido, como `month()`.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function sameStretchLastMonth(Workspace $workspace, ?CarbonImmutable $now = null): array
    {
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        $now = ($now ?? CarbonImmutable::now($tz))->setTimezone($tz);
        $start = $now->startOfMonth();

        // El mismo corte de Resultados, la API y los informes (0.76.0).
        return Period::sameDaysLastMonth($start, $start->addMonth(), $now);
    }

    /** La clave de caché de un tramo (a la hora: el tramo del mes anterior cambia cada hora). */
    public static function stretchKey(CarbonImmutable $from, CarbonImmutable $to): string
    {
        return $from->format('YmdH').'-'.$to->format('YmdH');
    }
}
