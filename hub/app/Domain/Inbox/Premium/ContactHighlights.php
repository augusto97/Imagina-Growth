<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Premium;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Surveys\Support\HdyhauAnswers;
use App\Support\Dates\CalendarDays;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * «Destacados» del contacto (0.19.0, competencia-experiencia.md §3 #27): seis datos que dicen quién es sin abrir
 * pestañas, **los mismos** en el perfil del contacto y en el perfil del chat. Solo claves y cifras (la interfaz los pone
 * en palabras); sin correo, teléfono ni dirección.
 *
 * - Tienda (`store`): valor y pedidos, último pedido, próxima compra esperada, riesgo de abandono, puntos y nivel, y de
 *   dónde llegó.
 * - Servicios (`services`): etapa del lead y servicio, valor del lead, próxima cita, temperatura y puntaje, de dónde
 *   llegó y último contacto.
 * - Cuál se usa: tienda si la persona ya compró; servicios si tiene un lead o una cita; si no, tienda si el negocio
 *   tiene pedidos.
 *
 * `days` (último pedido, último contacto) son días de calendario en la zona del negocio (`CalendarDays`, 0.26.1): 0 es
 * hoy y 1 es ayer.
 *
 * Los hechos de `facts()` son los que lee el resumen de 3 líneas (`ContactRecap`): toda cifra del resumen sale de ahí.
 */
final class ContactHighlights
{
    /**
     * @return array{kind: 'store'|'services', items: list<array{key: string, value: array<string, mixed>|null, empty?: string}>}
     */
    public static function for(Contact $contact): array
    {
        $ids = ExportContactData::contactIds($contact);
        $lead = Lead::query()->whereIn('contact_id', $ids)->whereNull('won_at')->whereNull('lost_at')->orderByDesc('created_at')->first()
            ?? Lead::query()->whereIn('contact_id', $ids)->orderByDesc('created_at')->first();
        $appointment = Appointment::query()->whereIn('contact_id', $ids)->whereIn('status', Appointment::ACTIVE)->where('starts_at', '>=', now())->orderBy('starts_at')->first();
        $kind = self::kind($contact, $lead !== null || $appointment !== null);

        // «Hace cuántos días» se cuenta en días de calendario en la zona del negocio (0.26.1, E15): lo de ayer no es «hoy».
        $tz = CalendarDays::zone((string) DB::table('workspaces')->where('id', $contact->workspace_id)->value('timezone'));
        $items = $kind === 'store' ? self::store($contact, $tz) : self::services($contact, $lead, $appointment, $ids, $tz);

        return ['kind' => $kind, 'items' => $items];
    }

    /** @return 'store'|'services' */
    private static function kind(Contact $contact, bool $hasServices): string
    {
        if ((int) $contact->getAttribute('orders_count') > 0) {
            return 'store';
        }
        if ($hasServices) {
            return 'services';
        }

        return Order::query()->exists() ? 'store' : 'services';
    }

    /**
     * Sin dato, `empty` dice por qué en palabras (0.27.0, K7): «La estimamos desde su segunda compra», no un «—».
     *
     * @return list<array{key: string, value: array<string, mixed>|null, empty?: string}>
     */
    private static function store(Contact $contact, string $tz): array
    {
        $date = fn (string $attr): ?CarbonInterface => $contact->getAttribute($attr) instanceof CarbonInterface ? $contact->getAttribute($attr) : null;
        $last = $date('last_order_at');
        $next = $date('expected_next_order_at');
        $tierId = $contact->getAttribute('tier_id');
        $tier = is_string($tierId) && $tierId !== '' ? DB::table('loyalty_tiers')->where('workspace_id', $contact->workspace_id)->where('id', $tierId)->value('name') : null;
        $points = (int) $contact->getAttribute('points_balance');
        $churn = $contact->getAttribute('churn_band');
        $orders = (int) $contact->getAttribute('orders_count');
        $estimate = match (true) {
            $orders === 0 => 'first_purchase',
            $orders === 1 => 'second_purchase',
            default => 'nightly',
        };

        return self::explained([
            ['key' => 'value', 'value' => ['amount' => (string) round((float) $contact->getAttribute('revenue_total_ws')), 'orders' => $orders]],
            ['key' => 'last_order', 'value' => $last !== null ? ['date' => $last->toIso8601String(), 'days' => CalendarDays::since($last, $tz)] : null, 'empty' => 'no_orders'],
            ['key' => 'next_order', 'value' => $next !== null ? ['date' => $next->toIso8601String(), 'overdue' => $next->isPast()] : null, 'empty' => $estimate],
            ['key' => 'churn', 'value' => is_string($churn) && $churn !== '' ? ['band' => $churn] : null, 'empty' => $orders === 0 ? 'first_purchase' : 'nightly'],
            ['key' => 'loyalty', 'value' => $points > 0 || is_string($tier) ? ['points' => $points, 'tier' => is_string($tier) ? $tier : null] : null, 'empty' => 'no_points'],
            ['key' => 'origin', 'value' => self::origin($contact), 'empty' => 'unknown_origin'],
        ]);
    }

    /**
     * Deja `empty` solo donde no hay dato.
     *
     * @param  list<array{key: string, value: array<string, mixed>|null, empty?: string}>  $items
     * @return list<array{key: string, value: array<string, mixed>|null, empty?: string}>
     */
    private static function explained(array $items): array
    {
        return array_map(function (array $item): array {
            if ($item['value'] !== null) {
                unset($item['empty']);
            }

            return $item;
        }, $items);
    }

    /**
     * @param  list<string>  $ids
     * @return list<array{key: string, value: array<string, mixed>|null, empty?: string}>
     */
    private static function services(Contact $contact, ?Lead $lead, ?Appointment $appointment, array $ids, string $tz): array
    {
        $stage = null;
        if ($lead !== null) {
            $label = Pipelines::for($lead)->stage($lead->stage)['label'] ?? $lead->stage;
            $stage = ['stage' => $lead->stage, 'label' => is_string($label) ? $label : $lead->stage, 'service' => $lead->service, 'open' => $lead->won_at === null && $lead->lost_at === null];
        }
        $service = $appointment !== null ? BookingService::query()->whereKey($appointment->service_id)->value('name') : null;
        $lastContact = collect([
            $contact->getAttribute('last_seen_at'),
            DB::table('conversations')->where('workspace_id', $contact->workspace_id)->whereIn('contact_id', $ids)->max('last_message_at'),
            $lead?->last_activity_at,
        ])->map(fn ($v) => $v instanceof CarbonInterface ? $v : (is_string($v) ? now()->parse($v) : null))->filter()->sortDesc()->first();

        return self::explained([
            ['key' => 'lead_stage', 'value' => $stage, 'empty' => 'no_lead'],
            ['key' => 'lead_value', 'value' => $lead !== null && $lead->value_ws !== null && (float) $lead->value_ws > 0 ? ['amount' => (string) round((float) $lead->value_ws)] : null, 'empty' => 'no_value'],
            ['key' => 'next_appointment', 'value' => $appointment !== null ? ['starts_at' => $appointment->starts_at->toIso8601String(), 'status' => $appointment->status, 'service' => is_string($service) ? $service : null] : null, 'empty' => 'no_appointment'],
            ['key' => 'temperature', 'value' => $lead !== null ? ['temperature' => $lead->temperature, 'score' => $lead->score] : null, 'empty' => 'no_lead'],
            ['key' => 'origin', 'value' => self::origin($contact), 'empty' => 'unknown_origin'],
            ['key' => 'last_contact', 'value' => $lastContact instanceof CarbonInterface ? ['date' => $lastContact->toIso8601String(), 'days' => CalendarDays::since($lastContact, $tz)] : null, 'empty' => 'no_contact'],
        ]);
    }

    /** @return array{channel: string, campaign: string|null}|null */
    private static function origin(Contact $contact): ?array
    {
        $touch = $contact->getAttribute('first_source');
        $touch = is_array($touch) ? $touch : (is_string($touch) ? json_decode($touch, true) : null);
        $channel = is_array($touch) && is_string($touch['channel'] ?? null) && $touch['channel'] !== '' ? $touch['channel'] : null;
        if ($channel === null) {
            $hdyhau = $contact->getAttribute('hdyhau');

            return is_string($hdyhau) && $hdyhau !== '' ? ['channel' => 'hdyhau:'.HdyhauAnswers::text(HdyhauAnswers::labels($contact->workspace_id), $hdyhau), 'campaign' => null] : null;
        }
        $campaign = is_array($touch) && is_string($touch['utm_campaign'] ?? null) ? mb_substr($touch['utm_campaign'], 0, 80) : null;

        return ['channel' => $channel, 'campaign' => $campaign];
    }

    /**
     * Los destacados como hechos para el resumen (sin nombres de personas ni datos de contacto).
     *
     * @param  array{kind: 'store'|'services', items: list<array{key: string, value: array<string, mixed>|null, empty?: string}>}  $highlights
     * @param  string  $timezone  el día de la cita es el del negocio: a las 7:00 p. m. en Colombia, en UTC ya es mañana (0.83.0)
     * @return array<string, mixed>
     */
    public static function facts(array $highlights, string $timezone): array
    {
        $out = ['tipo' => $highlights['kind'] === 'store' ? 'tienda' : 'servicios'];
        foreach ($highlights['items'] as $item) {
            $v = $item['value'];
            if ($v === null) {
                continue;
            }
            match ($item['key']) {
                'lead_stage' => $out += array_filter(['etapa_del_lead' => $v['label'] ?? null, 'servicio_de_interes' => $v['service'] ?? null, 'lead_abierto' => $v['open'] ?? null], fn ($x) => $x !== null),
                'lead_value' => $out['valor_del_lead'] = $v['amount'],
                'next_appointment' => $out += array_filter(['proxima_cita' => CarbonImmutable::parse((string) $v['starts_at'])->setTimezone($timezone)->toDateString(), 'servicio_de_la_cita' => $v['service'] ?? null], fn ($x) => $x !== null),
                'temperature' => $out += ['temperatura' => $v['temperature'], 'puntaje' => $v['score']],
                'last_contact' => $out['dias_desde_el_ultimo_contacto'] = $v['days'],
                'origin' => $out['como_llego'] = $v['channel'],
                default => null,
            };
        }

        return $out;
    }
}
