<?php

declare(strict_types=1);

namespace App\Domain\Consent\Queries;

use App\Domain\Consent\Policy\ChatGuard;
use App\Domain\Consent\Policy\LegalWindow;
use App\Domain\Consent\Support\DeferralLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Holidays\Holidays;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Las reglas de envío a la vista (0.34.0, revisión de módulos M10; cumplimiento.md §4 a §7): el horario legal de cada
 * país donde hay contactos (el del negocio primero), los próximos festivos, los límites de frecuencia que el negocio
 * ajusta (`settings.frequency`, los mismos de SendPolicy y de la recomendación que los baja) y lo aplazado esta semana
 * con su motivo, más lo que espera ahora para salir.
 *
 * El horario legal y los festivos no se cambian: son la ley (o nuestro estándar donde no hay ley). Los límites solo se
 * ajustan dentro de lo que permite: uno al día por persona sumando canales y hasta `MAX_PER_WEEK` por semana.
 */
final class SendingRules
{
    /** Uno al día por persona, sumando canales (Ley 2300 art. 3 y 5; el mismo estándar en todos los países). */
    public const PER_DAY = 1;

    /** Uno al día y nunca el domingo: seis por semana como mucho. */
    public const MAX_PER_WEEK = 6;

    /** El tope semanal de un negocio nuevo (CreateWorkspace::defaultSettings). */
    public const DEFAULT_PER_WEEK = 3;

    /** Países con contactos que se muestran además del del negocio. */
    public const OTHER_COUNTRIES = 3;

    /** Cuántos días hacia adelante se buscan festivos, y cuántos se muestran por país. */
    public const HOLIDAY_DAYS = 90;

    public const HOLIDAY_LIMIT = 6;

    /**
     * @return array{
     *     country: string, timezone: string,
     *     countries: list<array{country: string, own_rules: bool, timezone: string, contacts: int, days: list<array{day: int, from: string|null, to: string|null}>,
     *         open_now: bool, closed_reason: string|null, next_open: string|null, holidays: list<array{date: string, name: string}>}>,
     *     frequency: array{per_day: int, per_week: int, one_channel_per_week: bool, max_per_week: int, default_per_week: int, skip_complaints: bool, pause_active_chat: bool},
     *     week: array{from: string, to: string, total: int, reasons: list<array{reason: string, n: int}>, last_week_total: int},
     *     waiting: array{total: int, messages: int, campaigns: int, flows: int, next_at: string|null}
     * }
     */
    public function handle(Workspace $workspace, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $ws = $workspace->id;
        $country = strtoupper((string) ($workspace->country ?: 'CO'));
        $tz = DeferralLog::timezone($workspace);

        $contacts = DB::table('contacts')->where('workspace_id', $ws)->whereNotNull('country')->where('country', '!=', '')
            ->groupBy('country')->selectRaw('UPPER(country) AS c, COUNT(*) AS n')->orderByDesc('n')->orderBy('c')->pluck('n', 'c')->all();
        $codes = [$country];
        foreach (array_keys($contacts) as $code) {
            if (count($codes) > self::OTHER_COUNTRIES) {
                break;
            }
            if (! in_array((string) $code, $codes, true) && preg_match('/^[A-Z]{2}$/', (string) $code) === 1) {
                $codes[] = (string) $code;
            }
        }
        $countries = [];
        foreach ($codes as $code) {
            $countries[] = $this->country($code, $code === $country ? $workspace->timezone : null, (int) ($contacts[$code] ?? 0), $now);
        }

        $frequency = (array) $workspace->setting('frequency', []);
        $local = $now->setTimezone($tz);
        $weekFrom = $local->startOfWeek(CarbonImmutable::MONDAY);
        $reasons = array_values(DB::table('send_deferral_days')->where('workspace_id', $ws)
            ->whereBetween('day', [$weekFrom->toDateString(), $local->toDateString()])
            ->groupBy('reason')->selectRaw('reason, SUM(n) AS n')->orderByDesc('n')->orderBy('reason')->get()
            ->map(fn ($r) => ['reason' => (string) $r->reason, 'n' => (int) $r->n])->all());
        $lastWeek = (int) DB::table('send_deferral_days')->where('workspace_id', $ws)
            ->whereBetween('day', [$weekFrom->subWeek()->toDateString(), $weekFrom->subDay()->toDateString()])->sum('n');

        return [
            'country' => $country,
            'timezone' => $tz,
            'countries' => $countries,
            'frequency' => [
                'per_day' => self::PER_DAY,
                'per_week' => max(1, min(self::MAX_PER_WEEK, (int) ($frequency['marketing_per_week'] ?? self::DEFAULT_PER_WEEK))),
                'one_channel_per_week' => ! empty($frequency['one_channel_per_week']),
                'max_per_week' => self::MAX_PER_WEEK,
                'default_per_week' => self::DEFAULT_PER_WEEK,
            ] + ChatGuard::settings($workspace),
            'week' => [
                'from' => $weekFrom->toDateString(),
                'to' => $local->toDateString(),
                'total' => array_sum(array_column($reasons, 'n')),
                'reasons' => $reasons,
                'last_week_total' => $lastWeek,
            ],
            'waiting' => $this->waiting($ws),
        ];
    }

    /**
     * @return array{country: string, own_rules: bool, timezone: string, contacts: int, days: list<array{day: int, from: string|null, to: string|null}>,
     *     open_now: bool, closed_reason: string|null, next_open: string|null, holidays: list<array{date: string, name: string}>}
     */
    private function country(string $code, ?string $timezone, int $contacts, CarbonImmutable $now): array
    {
        $tz = LegalWindow::timezoneFor($code, $timezone);
        $windows = LegalWindow::windowsFor($code);
        $days = [];
        foreach (range(1, 7) as $day) {
            $days[] = ['day' => $day, 'from' => $windows[$day][0] ?? null, 'to' => $windows[$day][1] ?? null];
        }
        $closed = LegalWindow::closedReason($code, $now, $tz);
        $today = $now->setTimezone($tz)->startOfDay();
        $until = $today->addDays(self::HOLIDAY_DAYS);
        $holidays = [];
        foreach (array_unique([$today->year, $until->year]) as $year) {
            foreach (Holidays::forYear($code, $year) as $date => $name) {
                if ($date >= $today->toDateString() && $date <= $until->toDateString() && count($holidays) < self::HOLIDAY_LIMIT) {
                    $holidays[] = ['date' => $date, 'name' => $name];
                }
            }
        }

        return [
            'country' => $code,
            // Colombia y México tienen sus franjas; los demás usan el estándar de Colombia (cumplimiento.md §7).
            'own_rules' => isset(LegalWindow::WINDOWS[$code]),
            'timezone' => $tz,
            'contacts' => $contacts,
            'days' => $days,
            'open_now' => $closed === null,
            'closed_reason' => $closed,
            'next_open' => $closed === null ? null : LegalWindow::nextOpen($code, $now, $tz)->toIso8601String(),
            'holidays' => $holidays,
        ];
    }

    /**
     * Lo que espera ahora para salir: mensajes aplazados, destinatarios de campañas aplazados y recorridos detenidos en un
     * paso aplazado, con el primer momento en que vuelven a intentarlo.
     *
     * @return array{total: int, messages: int, campaigns: int, flows: int, next_at: string|null}
     */
    private function waiting(string $ws): array
    {
        $messages = DB::table('messages')->where('workspace_id', $ws)->where('status', 'deferred')
            ->selectRaw('COUNT(*) AS n, MIN(deferred_until) AS next_at')->first();
        $campaigns = DB::table('campaign_recipients')->where('workspace_id', $ws)->where('status', 'deferred')
            ->selectRaw('COUNT(*) AS n, MIN(scheduled_for) AS next_at')->first();
        $flows = DB::table('flow_run_steps as s')->join('flow_runs as r', 'r.id', '=', 's.run_id')
            ->where('s.workspace_id', $ws)->where('r.workspace_id', $ws)->where('s.outcome', 'deferred')->where('r.status', 'waiting')
            ->where('r.is_holdout', false) // el grupo de control espera el mismo horario, pero no va a recibir nada (0.76.0)
            ->selectRaw('COUNT(DISTINCT r.id) AS n, MIN(r.next_run_at) AS next_at')->first();
        $next = array_filter([$messages->next_at ?? null, $campaigns->next_at ?? null, $flows->next_at ?? null]);
        $counts = [(int) ($messages->n ?? 0), (int) ($campaigns->n ?? 0), (int) ($flows->n ?? 0)];

        return [
            'total' => array_sum($counts),
            'messages' => $counts[0],
            'campaigns' => $counts[1],
            'flows' => $counts[2],
            'next_at' => $next === [] ? null : CarbonImmutable::parse(min($next), 'UTC')->toIso8601String(),
        ];
    }
}
