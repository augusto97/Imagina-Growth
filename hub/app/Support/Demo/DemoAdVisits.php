<?php

declare(strict_types=1);

namespace App\Support\Demo;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * De qué anuncio vinieron las citas del negocio de servicios de prueba (0.94.0, `DemoServicesSeeder`): cuatro meses de gasto en dos campañas
 * de Meta y una de Google, los chats que abrió cada anuncio antes de la cita y quién dijo que una persona no llegó. Una campaña trae a cada
 * persona por mucho menos que la otra, y quedan unas citas sin marcar para probar la lista. Siempre igual para las mismas citas.
 */
final class DemoAdVisits
{
    /** Por red y campaña: cuánto gasta al día y sus anuncios. */
    private const CAMPAIGNS = [
        ['meta', '120210450001', 'Valoración gratis', 6500, [['120210450011', 'Video: así es tu primera cita'], ['120210450012', 'Foto del equipo']]],
        ['meta', '120210450002', 'Promo de temporada', 17500, [['120210450021', 'Carrusel de precios']]],
        ['google', '21044500001', 'Búsqueda: cerca de mí', 9000, [['7004450001', 'Anuncio de búsqueda']]],
    ];

    private const DAYS = 120;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /** @return int cuántas citas quedaron con su anuncio */
    public function handle(Workspace $workspace, ?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();

        return $this->current->run($workspace, function () use ($workspace, $now): int {
            if (DB::table('ad_spend_daily')->where('workspace_id', $workspace->id)->exists()) {
                return 0;
            }
            $this->spend($workspace, $now);

            return $this->visits($workspace);
        });
    }

    private function spend(Workspace $workspace, CarbonImmutable $now): void
    {
        $rows = [];
        foreach (self::CAMPAIGNS as [$platform, $campaign, $name, $daily, $ads]) {
            foreach ($ads as $n => [$ad, $adName]) {
                for ($day = 1; $day <= self::DAYS; $day++) {
                    // Los fines de semana gasta un poco menos, y cada día algo distinto.
                    $date = $now->subDays($day);
                    $spend = (int) round($daily / count($ads) * ($date->isWeekend() ? 0.8 : 1.05) * (0.9 + (($day * 7 + $n * 3) % 5) * 0.05));
                    $rows[] = ['workspace_id' => $workspace->id, 'platform' => $platform, 'date' => $date->toDateString(), 'campaign_id' => $campaign, 'campaign_name' => $name,
                        'adset_id' => $campaign.'0', 'ad_id' => $ad, 'ad_name' => $adName, 'spend' => $spend, 'currency' => $workspace->currency, 'impressions' => $spend, 'clicks' => intdiv($spend, 400)];
                }
            }
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('ad_spend_daily')->insert($chunk);
        }
    }

    private function visits(Workspace $workspace): int
    {
        $known = 0;
        $form = (string) Str::ulid();
        foreach (Appointment::query()->orderBy('created_at')->orderBy('id')->get(['id', 'contact_id', 'created_at', 'starts_at', 'status']) as $i => $visit) {
            // De cada diez citas: tres de la campaña que rinde (y las que trajo su enlace), cuatro de la otra, dos de Google, y una que no se sabe.
            $ad = ['120210450011', null, '120210450021', '120210450012', 'google', '120210450021', '120210450021', 'google', '120210450021', '120210450012'][$i % 10];
            $at = CarbonImmutable::instance($visit->created_at ?? $visit->starts_at)->subMinutes(35 + $i % 50)->utc();
            if ($ad === 'google') {
                // La que llenó el formulario de la web después de tocar el anuncio.
                DB::table('lead_ad_leads')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $workspace->id, 'source_id' => $form, 'platform' => 'google', 'external_id' => 'demo-'.$visit->id,
                    'contact_id' => $visit->contact_id, 'campaign_id' => '21044500001', 'ad_id' => '7004450001', 'is_test' => false, 'status' => 'processed',
                    'received_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
            } elseif ($ad !== null) {
                DB::table('ad_chat_arrivals')->insert(['workspace_id' => $workspace->id, 'contact_id' => $visit->contact_id, 'conversation_id' => (string) Str::ulid(), 'message_id' => (string) Str::ulid(),
                    'channel' => 'whatsapp', 'platform' => 'meta', 'source_type' => 'ad', 'ad_id' => $ad, 'has_click_id' => true, 'arrived_at' => $at]);
            }
            $known += $ad !== null ? 1 : 0;
            // De las no asistidas, dos de cada tres las dijo una persona; las demás las pasó la app sola y siguen sin marcar.
            if ($visit->status === 'no_show' && $i % 3 !== 0) {
                DB::table('audit_logs')->insert(['workspace_id' => $workspace->id, 'action' => 'appointment.no-show', 'subject_type' => 'Appointment', 'subject_id' => $visit->id,
                    'created_at' => CarbonImmutable::instance($visit->starts_at)->addHour()->utc()]);
            }
        }

        // Las cuatro últimas que se cumplieron siguen sin marcar: son las que se prueban en «Citas sin marcar».
        Appointment::query()->where('status', 'completed')->orderByDesc('starts_at')->limit(4)->update(['status' => 'confirmed']);

        return $known;
    }
}
