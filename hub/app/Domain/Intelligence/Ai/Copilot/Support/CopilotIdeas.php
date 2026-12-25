<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Copilot\Support;

use App\Domain\Campaigns\Support\CommercialCalendar;
use App\Domain\Flows\Models\Flow;
use App\Domain\Segments\Models\Segment;
use App\Domain\Services\Verticals\VerticalCatalog;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Queries\WorkspaceFeatures;
use Carbon\CarbonImmutable;

/**
 * Ideas de «Crear con IA» con tus números (0.34.0, revisión de módulos M13; modulos.md M10): en lugar de los ejemplos
 * fijos, pedidos armados con lo que ya tiene el negocio —el tamaño de sus grupos del sistema (calculados cada noche) y
 * la próxima fecha del calendario comercial—. Sin IA y sin datos de personas: solo cuántos y cuántos días. La SPA
 * escribe el pedido con sus textos (`copilot.ideas.*`) y, si faltan, completa con los ejemplos de siempre.
 */
final class CopilotIdeas
{
    /** Desde cuántas personas un grupo vale una idea. */
    public const MIN_PEOPLE = 5;

    /** Cuántas ideas por tipo (campañas y automatizaciones). */
    public const PER_KIND = 3;

    /** Hasta cuántos días adelante se mira el calendario comercial. */
    public const MOMENT_DAYS = 45;

    /**
     * Las ideas de la tienda: la clave, el tipo y los grupos que suma (por `system_key`).
     *
     * @var array<string, array{kind: 'campaign'|'flow', segments: list<string>}>
     */
    private const STORE = [
        'at_risk' => ['kind' => 'campaign', 'segments' => ['rfm_at_risk', 'rfm_cant_lose']],
        'champions' => ['kind' => 'campaign', 'segments' => ['rfm_champions']],
        'hibernating' => ['kind' => 'campaign', 'segments' => ['rfm_hibernating', 'rfm_about_to_sleep']],
        'second_purchase' => ['kind' => 'flow', 'segments' => ['one_order_60d']],
        'abandoned_cart' => ['kind' => 'flow', 'segments' => ['abandoned_cart_7d']],
        'vip_quiet' => ['kind' => 'flow', 'segments' => ['vip_no_purchase_90d']],
    ];

    /** @var array<string, array{kind: 'campaign'|'flow', segments: list<string>}> */
    private const SERVICES = [
        'leads_open' => ['kind' => 'campaign', 'segments' => ['leads_open']],
        'no_show' => ['kind' => 'campaign', 'segments' => ['appointment_no_show']],
        'lost_leads' => ['kind' => 'campaign', 'segments' => ['leads_lost_90d']],
        'attended' => ['kind' => 'flow', 'segments' => ['appointment_attended']],
        'hot_leads' => ['kind' => 'flow', 'segments' => ['leads_hot']],
    ];

    /** Las de quien agenda. */
    private const APPOINTMENTS = ['no_show', 'attended'];

    /**
     * @return list<array{kind: 'campaign'|'flow', key: string, facts: array<string, int|string>}>
     */
    public static function for(Workspace $workspace, ?CarbonImmutable $today = null): array
    {
        $profile = VerticalCatalog::forWorkspace($workspace);
        $type = (string) $profile['business_type'];
        // Una tienda que no manda sus pedidos (0.95.0) no tiene grupos por compra ni carritos: las ideas son de quien le preguntó.
        $orders = app(WorkspaceFeatures::class)->for($workspace)['capabilities']['orders'];
        $catalog = match (WorkspaceFeatures::salesType($type, $orders)) {
            'services' => $type === 'store' ? array_diff_key(self::SERVICES, array_flip(self::APPOINTMENTS)) : self::SERVICES,
            'both' => self::STORE + self::SERVICES,
            default => self::STORE,
        };

        $keys = array_values(array_unique(array_merge(...array_values(array_map(fn (array $i) => $i['segments'], $catalog)))));
        /** @var array<string, int> $sizes */
        $sizes = Segment::query()->whereIn('system_key', $keys)->whereNotNull('last_computed_at')->pluck('member_count', 'system_key')->map(fn ($n) => (int) $n)->all();
        // Una automatización de carrito abandonado ya activa: la idea sobra.
        $cartFlow = Flow::query()->where('status', Flow::ACTIVE)->where('trigger->event', 'cart.abandoned')->exists();

        $ideas = [];
        foreach ($catalog as $key => $idea) {
            if ($key === 'abandoned_cart' && $cartFlow) {
                continue;
            }
            $count = array_sum(array_map(fn (string $k) => $sizes[$k] ?? 0, $idea['segments']));
            if ($count >= self::MIN_PEOPLE) {
                $ideas[] = ['kind' => $idea['kind'], 'key' => $key, 'facts' => ['count' => $count]];
            }
        }
        // Los grupos más grandes primero, dentro de cada tipo.
        usort($ideas, fn (array $a, array $b) => $b['facts']['count'] <=> $a['facts']['count']);

        $moment = self::nextMoment($workspace, $type, $profile['vertical'] ?? null, $today);
        $campaigns = array_values(array_filter($ideas, fn (array $i) => $i['kind'] === 'campaign'));
        if ($moment !== null) {
            array_unshift($campaigns, $moment);
        }
        $flows = array_values(array_filter($ideas, fn (array $i) => $i['kind'] === 'flow'));

        return [...array_slice($campaigns, 0, self::PER_KIND), ...array_slice($flows, 0, self::PER_KIND)];
    }

    /**
     * La próxima fecha comercial que todavía se alcanza a preparar (su día de envío no pasó y empieza dentro de
     * `MOMENT_DAYS`): el nombre, cuántos días faltan y el día ideal para enviar.
     *
     * @return array{kind: 'campaign', key: string, facts: array<string, int|string>}|null
     */
    private static function nextMoment(Workspace $workspace, string $type, mixed $vertical, ?CarbonImmutable $today): ?array
    {
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        $today ??= CarbonImmutable::now($tz)->startOfDay();
        $country = in_array($workspace->country, CommercialCalendar::COUNTRIES, true) ? (string) $workspace->country : 'CO';
        foreach (CommercialCalendar::upcoming($country, $type, is_string($vertical) ? $vertical : null, $today, self::MOMENT_DAYS) as $m) {
            $sendOn = (string) $m['starts_communicating'];
            if ($sendOn < $today->toDateString()) {
                continue;
            }

            return ['kind' => 'campaign', 'key' => 'moment', 'facts' => [
                'moment' => (string) $m['name'],
                'days' => (int) $today->diffInDays(CarbonImmutable::parse((string) $m['date'], $tz), false),
                'send_on' => $sendOn,
            ]];
        }

        return null;
    }
}
