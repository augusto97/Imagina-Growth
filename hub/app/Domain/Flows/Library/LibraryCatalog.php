<?php

declare(strict_types=1);

namespace App\Domain\Flows\Library;

use App\Domain\Strategies\StrategyRegistry;

/**
 * Cómo se presenta la biblioteca de flujos en la galería de «Nueva automatización» (rediseño v2 §11.4, Mensajes):
 * el objetivo de cada flujo, a qué tipo de negocio sirve (`store`, `services` o `both`), las verticales y el lugar en
 * que se recomienda (los de su estrategia, `StrategyRegistry`) y la estrategia que lo usa, para enlazar a ella en lugar
 * de repetirla. Los flujos sin estrategia (poscompra, recordatorio de cita…) solo tienen su objetivo y su audiencia.
 */
final class LibraryCatalog
{
    /** Objetivos de la galería, en el orden en que se muestran. `attention` (0.93.0): que nadie se quede esperando. */
    public const GOALS = ['recover_sales', 'sell_again', 'loyalty', 'capture', 'reputation', 'convert_leads', 'appointments', 'attention'];

    /** @var array<string, array{0: string, 1: string}> clave → [objetivo, audiencia] */
    private const META = [
        'welcome' => ['capture', 'store'],
        'abandoned_cart' => ['recover_sales', 'store'],
        'abandoned_checkout' => ['recover_sales', 'store'],
        'browse_abandonment' => ['recover_sales', 'store'],
        'payment_pending' => ['recover_sales', 'store'],
        'cod_confirm' => ['recover_sales', 'store'],
        'post_purchase' => ['loyalty', 'store'],
        'review_request' => ['reputation', 'store'],
        'second_purchase' => ['sell_again', 'store'],
        'replenishment' => ['sell_again', 'store'],
        'winback' => ['sell_again', 'store'],
        'vip_welcome' => ['loyalty', 'store'],
        'birthday' => ['loyalty', 'store'],
        'back_in_stock' => ['sell_again', 'store'],
        'points_expiring' => ['loyalty', 'store'],
        'referral_invite' => ['loyalty', 'store'],
        'nps' => ['reputation', 'store'],
        'service_lead' => ['convert_leads', 'services'],
        'appointment_reminder' => ['appointments', 'services'],
        'renewal' => ['sell_again', 'services'],
        'lead_nurture' => ['convert_leads', 'services'],
        'quote_followup' => ['convert_leads', 'services'],
        'appointment_confirmation' => ['appointments', 'services'],
        'no_show_recovery' => ['appointments', 'services'],
        'post_service' => ['reputation', 'services'],
        'periodic_service' => ['sell_again', 'both'],
        'event_registration' => ['appointments', 'services'],
        'enrollment_followup' => ['convert_leads', 'services'],
        'property_interest' => ['convert_leads', 'services'],
        'lost_lead_revival' => ['convert_leads', 'services'],
        'new_client_welcome' => ['loyalty', 'services'],
        'services_reactivation' => ['sell_again', 'services'],
        'cross_sell' => ['sell_again', 'store'],
        'delivery_check' => ['reputation', 'store'],
        'first_purchase_anniversary' => ['loyalty', 'store'],
        'renewal_failed' => ['recover_sales', 'store'],
        'shipment_updates' => ['loyalty', 'store'],
        'subscription_retention' => ['loyalty', 'store'],
        // Cuando algo no pasa (0.93.0).
        'payment_link_unpaid' => ['recover_sales', 'both'],
        'appointment_unconfirmed' => ['appointments', 'services'],
        'order_not_shipped' => ['attention', 'store'],
        'subscription_renews' => ['loyalty', 'store'],
        'chat_unanswered' => ['attention', 'both'],
        'ai_reactivate' => ['sell_again', 'both'],
    ];

    /**
     * Las de tienda que también sirven en una web que no manda los pedidos (0.95.0, Shopify con la línea de código): no esperan uno, ni un carrito, ni regalan
     * un cupón que ahí nadie puede crear (la bienvenida y el cumpleaños son eso).
     */
    private const WITHOUT_ORDERS = ['browse_abandonment'];

    /** ¿Necesita los pedidos o los cupones de la tienda? En una web que no los tiene no arrancaría, o prometería algo que no va a llegar (0.95.0). */
    public static function needsOrders(string $key): bool
    {
        return self::audience($key) === 'store' && ! in_array($key, self::WITHOUT_ORDERS, true);
    }

    public static function goal(string $key): string
    {
        return self::META[$key][0] ?? 'sell_again';
    }

    /** `store`, `services` o `both`. */
    public static function audience(string $key): string
    {
        return self::META[$key][1] ?? 'both';
    }

    /** La estrategia que lo usa (la tarjeta enlaza a ella), o null. */
    public static function strategy(string $key): ?string
    {
        return StrategyRegistry::forFlow($key) ?? (StrategyRegistry::find($key) !== null ? $key : null);
    }

    /**
     * Las verticales a las que sirve según su estrategia (null = todas las de su tipo de negocio).
     *
     * @return list<string>|null
     */
    public static function verticals(string $key): ?array
    {
        $strategy = self::strategy($key);
        $definition = $strategy !== null ? StrategyRegistry::find($strategy) : null;

        return $definition?->verticals;
    }

    /** Las que se le recomiendan a una tienda que vende conversando (0.95.0), en orden: la que le responde a quien pregunta y las que lo siguen. */
    private const BY_CHAT = ['service_lead', 'quote_followup', 'browse_abandonment'];

    /** Su lugar en «Recomendadas para ti» para la vertical (el de su estrategia), o null. `$byChat`: vende, pero sus pedidos no llegan. */
    public static function rank(string $key, ?string $vertical, bool $byChat = false): ?int
    {
        if ($vertical === null) {
            return null;
        }
        if ($byChat) {
            $at = array_search($key, self::BY_CHAT, true);

            return $at === false ? null : $at + 1;
        }
        $strategy = self::strategy($key);

        return $strategy !== null ? StrategyRegistry::find($strategy)?->rankFor($vertical) : null;
    }

    /**
     * Los canales que usan sus envíos (WhatsApp, correo, SMS o el aviso del navegador, 0.57.0), en el orden en que aparecen. `chat`: contesta
     * en el chat donde la persona escribió, sea del canal que sea (0.93.0).
     *
     * @param  array<string, mixed>|null  $graph
     * @return list<string>
     */
    public static function channels(?array $graph): array
    {
        $out = [];
        foreach ((array) ($graph['nodes'] ?? []) as $node) {
            $type = (string) ($node['type'] ?? '');
            $channels = match ($type) {
                'send_whatsapp' => ['whatsapp'],
                'send_email' => ['email'],
                'send_sms' => ['sms'],
                'send_push' => ['push'],
                'chat_reply' => ['chat'],
                // El seguimiento con IA y «reactivar» prueban sus canales en orden.
                'lead_followup', 'ai_reactivate' => array_values(array_filter((array) ($node['config']['channels'] ?? []), 'is_string')),
                default => [],
            };
            foreach ($channels as $channel) {
                if (! in_array($channel, $out, true)) {
                    $out[] = $channel;
                }
            }
        }

        return $out;
    }

    /**
     * La forma del recorrido para la miniatura de la galería (0.61.0): cada paso con su tipo (y el canal de un
     * seguimiento con IA o «reactivar», el primero que prueba) y las conexiones con su rama, sin la configuración.
     *
     * @param  array<string, mixed>|null  $graph
     * @return array{nodes: list<array{id: string, type: string, channel?: string}>, edges: list<array{from: string, to: string, branch: string|null}>}|null
     */
    public static function shape(?array $graph): ?array
    {
        if ($graph === null) {
            return null;
        }
        $nodes = [];
        foreach ((array) ($graph['nodes'] ?? []) as $node) {
            if (! is_array($node) || ! isset($node['id'], $node['type'])) {
                continue;
            }
            $item = ['id' => (string) $node['id'], 'type' => (string) $node['type']];
            $channels = array_values(array_filter((array) ($node['config']['channels'] ?? []), 'is_string'));
            if (in_array($item['type'], ['lead_followup', 'ai_reactivate'], true) && $channels !== []) {
                $item['channel'] = $channels[0];
            }
            $nodes[] = $item;
        }
        $edges = [];
        foreach ((array) ($graph['edges'] ?? []) as $edge) {
            if (! is_array($edge) || ! isset($edge['from'], $edge['to'])) {
                continue;
            }
            $branch = $edge['branch'] ?? null;
            $edges[] = ['from' => (string) $edge['from'], 'to' => (string) $edge['to'], 'branch' => is_string($branch) && $branch !== '' ? $branch : null];
        }

        return ['nodes' => $nodes, 'edges' => $edges];
    }

    /**
     * Cuántos mensajes le manda como máximo a la persona un recorrido (los pasos de envío, de respuesta en el chat, de seguimiento con IA y de reactivar).
     *
     * @param  array<string, mixed>|null  $graph
     */
    public static function messages(?array $graph): int
    {
        return count(array_filter((array) ($graph['nodes'] ?? []), fn ($n) => in_array($n['type'] ?? null, ['send_whatsapp', 'send_email', 'send_sms', 'send_push', 'chat_reply', 'lead_followup', 'ai_reactivate'], true)));
    }
}
