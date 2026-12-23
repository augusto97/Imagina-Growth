<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Http;

use App\Domain\Campaigns\Actions\CreateCalendarCampaign;
use App\Domain\Campaigns\Actions\PrepareCalendarWhatsApp;
use App\Domain\Campaigns\Audience\AudienceReach;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Support\CalendarChannel;
use App\Domain\Campaigns\Support\CommercialCalendar;
use App\Domain\Segments\Models\Segment;
use App\Domain\Services\Verticals\VerticalCatalog;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Workspaces\Models\User;
use App\Support\Holidays\Holidays;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Calendario comercial del espacio de trabajo (rediseño v2 §11.5): los próximos momentos de su país que aplican a su
 * tipo de negocio y vertical, cada uno con la campaña sugerida (plantilla de la galería, canal, grupo de clientes,
 * cuándo enviarla y desde cuándo se avisa) y, si ya la creó, su ID. `POST calendar/{clave}/campaign` la deja lista en
 * borrador (CreateCalendarCampaign, idempotente). El canal lo decide `CalendarChannel` (0.28.0, M7): WhatsApp con un
 * número oficial, correo si no y solo si está conectado, o ninguno (`sending.channel` null) con el motivo en
 * `sending.notice` para que la pantalla diga qué conectar. Con un número oficial, cada fecha grande dice en qué va su
 * WhatsApp propio (`whatsapp`, 0.85.0) y `POST calendar/{clave}/whatsapp` lo manda a revisión de Meta cuando alguien lo pide.
 */
final class CalendarController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET /api/w/{ws}/calendar?days=180 */
    public function index(Request $request, AudienceReach $reach): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $data = $request->validate(['days' => ['nullable', 'integer', 'between:7,400']]);
        $ws = $this->current->get();
        $tz = (string) ($ws->timezone ?: 'America/Bogota');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $profile = VerticalCatalog::forWorkspace($ws);
        $country = CommercialCalendar::country($ws->country);
        $created = (array) ($ws->setting('calendar_campaigns') ?? []);
        $campaigns = Campaign::query()->whereIn('id', array_values(array_filter($created, 'is_string')))->get(['id', 'status'])->keyBy('id');
        $segments = Segment::query()->whereNotNull('system_key')->pluck('name', 'system_key');
        $sending = CalendarChannel::for((string) $ws->id);

        return response()->json([
            'country' => $country,
            'business_type' => $profile['business_type'],
            'vertical' => $profile['vertical'],
            // Todas las fechas van a quienes aceptaron promociones por ese canal: se dice cuántas personas son (0.84.0, revisión M22).
            'sending' => ['channel' => $sending['channel'], 'notice' => $sending['notice'], 'people' => $sending['channel'] !== null ? $reach->accepted($ws, $sending['channel']) : null],
            // Los festivos del país desde este mes hasta el año siguiente (0.61.0): ese día no sale marketing (LegalWindow).
            'holidays' => self::holidays($country, $today),
            'data' => array_map(function (array $m) use ($ws, $profile, $today, $created, $campaigns, $segments, $sending): array {
                $id = $created[$m['key'].':'.$m['year']] ?? null;
                $campaign = is_string($id) ? $campaigns->get($id) : null;
                $m['campaign'] = CalendarChannel::apply($m['campaign'], $sending);
                $entry = TemplateLibrary::entry($m['campaign']['template']);

                return [
                    'key' => $m['key'],
                    'year' => $m['year'],
                    'name' => $m['name'],
                    'date' => $m['date'],
                    'ends' => $m['ends'],
                    'send_on' => $m['starts_communicating'],
                    'notice_from' => $m['notice_from'],
                    'days_left' => (int) $today->diffInDays(CarbonImmutable::parse($m['date'], $today->getTimezone()), false),
                    'ideas' => $m['ideas'],
                    'overridden' => $m['overridden'],
                    'campaign' => [
                        'for' => $m['campaign']['for'],
                        'channel' => $sending['channel'] === null ? null : $m['campaign']['channel'],
                        'template_key' => $m['campaign']['template'],
                        'template_name' => $entry['name'] ?? null,
                        'subject' => $m['campaign']['channel'] === 'email' ? ($m['campaign']['copy']['subject'] ?? null) : null,
                        'segment_key' => $m['campaign']['segment'],
                        'segment_name' => $m['campaign']['segment'] !== null ? ($segments[$m['campaign']['segment']] ?? null) : null,
                    ],
                    'campaign_id' => $campaign !== null && $campaign->status !== Campaign::CANCELLED ? PrefixedId::encode(Campaign::ID_PREFIX, $campaign->id) : null,
                    'whatsapp' => $sending['whatsapp']?->present($m['campaign']['whatsapp'] ?? null, $ws, $profile),
                ];
            }, CommercialCalendar::upcoming($country, $profile['business_type'], $profile['vertical'], $today, (int) ($data['days'] ?? 180))),
        ]);
    }

    /**
     * @return list<array{date: string, name: string}>
     */
    public static function holidays(string $country, CarbonImmutable $today): array
    {
        $from = $today->startOfMonth()->toDateString();
        $out = [];
        foreach ([$today->year, $today->year + 1] as $year) {
            foreach (Holidays::forYear($country, $year) as $date => $name) {
                if ($date >= $from) {
                    $out[] = ['date' => (string) $date, 'name' => (string) $name];
                }
            }
        }
        usort($out, fn (array $a, array $b) => strcmp($a['date'], $b['date']));

        return $out;
    }

    /** POST /api/w/{ws}/calendar/{key}/campaign {year?} */
    public function campaign(Request $request, string $key, CreateCalendarCampaign $create): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate(['year' => ['nullable', 'integer', 'between:2020,2100']]);
        if (! in_array($key, CommercialCalendar::keys(), true)) {
            abort(404);
        }
        /** @var User $user */
        $user = $request->user();
        $result = $create->handle($this->current->get(), $key, isset($data['year']) ? (int) $data['year'] : null, $user->id);

        return response()->json(CampaignPresenter::make($result['campaign']) + ['created' => $result['created']], $result['created'] ? 201 : 200);
    }

    /** POST /api/w/{ws}/calendar/{key}/whatsapp — prepara el WhatsApp que nombra esa fecha: a revisión de Meta, una sola vez. */
    public function whatsapp(Request $request, string $key, PrepareCalendarWhatsApp $prepare): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        if (! in_array($key, CommercialCalendar::keys(), true)) {
            abort(404);
        }
        /** @var User $user */
        $user = $request->user();

        return response()->json(['key' => $key] + $prepare->handle($this->current->get(), $key, $user->id));
    }
}
