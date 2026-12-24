<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Pace;

use App\Domain\Campaigns\Actions\CampaignSender;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Support\DailyRoom;
use App\Domain\Consent\Policy\LegalWindow;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Support\Holidays\Holidays;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **La** cuenta de cuándo termina una campaña por tandas (0.93.0, docs/diseno/reglas-y-ritmo.md §5): la misma en «¿Cuándo sale?», en la
 * revisión, en la página de la campaña y en la lista. Recorre las tandas una por una como las abre `CampaignPace`, así que cuenta lo mismo:
 *
 * - la hora legal del país de cada persona, con sus domingos y festivos (`LegalWindow`),
 * - el horario que se eligió para el ritmo (todo el permitido, el del equipo o una franja),
 * - a cuántas personas por día le deja escribir el número o el dominio (`DailyRoom`),
 * - la prueba A/B: primero la muestra, después la espera y luego los demás,
 * - y la hora límite de la campaña: cuántas personas no alcanzan y con cuántas por tanda sí.
 *
 * Los chats que esperan no se pueden adivinar: la cuenta es «si no se detiene», y la pantalla lo dice.
 *
 * @phpstan-import-type Group from PaceAudience
 *
 * `because`: lo que la hace esperar además de las tandas (`hours` el horario elegido, `legal` la hora permitida, `limit` el tope del número,
 * `warmup` el dominio nuevo, `ab` la prueba A/B). `waits_for`: por qué no sale nadie ahora mismo (lo mismo o `between`, la tanda siguiente).
 *
 * @phpstan-type Run array{starts_at: string|null, ends_at: string|null, batches: int, days: list<array{date: string, people: int}>, left_out: int,
 *     because: list<string>, waits_for: string|null, closed_days: list<array{date: string, holiday: string|null}>, too_long: bool}
 * @phpstan-type Forecast array{people: int, estimated: bool, fits_with: int|null, per_day: int|null, starts_at: string|null, ends_at: string|null, batches: int,
 *     days: list<array{date: string, people: int}>, left_out: int, because: list<string>, waits_for: string|null, closed_days: list<array{date: string, holiday: string|null}>, too_long: bool}
 */
final class PaceForecast
{
    /** Hasta cuándo se cuenta: más allá, el ritmo no sirve y se dice. */
    private const HORIZON_DAYS = 120;

    /** Cuántos días se detallan: los que caben a la vista. */
    private const DAYS = 14;

    /** Los tamaños que se proponen cuando con el elegido no alcanzan todas. */
    private const SIZES = [10, 20, 30, 50, 75, 100, 150, 200, 300, 500, 750, 1000, 1500, 2000, 3000, 5000];

    public function __construct(private readonly PaceAudience $audience) {}

    /**
     * Con el ritmo guardado o con otro que la persona está probando (`$pace`), para quienes faltan (`PaceAudience`) o los que diga `$left` (la
     * revisión, que los acaba de contar).
     *
     * @param  array{groups: list<Group>, people: int, estimated: bool}|null  $left
     * @return Forecast|null null si no lleva ritmo
     */
    public function handle(Workspace $workspace, Campaign $campaign, ?Pace $pace = null, ?CarbonImmutable $now = null, ?array $left = null): ?array
    {
        $pace ??= Pace::of($campaign);
        if ($pace === null) {
            return null;
        }
        // Con el ritmo puesto, para que el tope del día sea el de una campaña por tandas aunque todavía no se haya guardado.
        $campaign = (clone $campaign)->forceFill(['pace' => $pace->toArray()]);
        $now = ($now ?? CarbonImmutable::now())->utc()->startOfSecond();
        $left ??= $this->audience->left($workspace, $campaign, $now);
        $run = $this->start($workspace, $campaign, $now);
        $result = $this->run($workspace, $campaign, $pace, $left['groups'], $now, $run);
        $fits = null;
        if ($result['left_out'] > 0) {
            foreach (self::SIZES as $size) {
                if ($size > $pace->size && $this->run($workspace, $campaign, $pace->withSize($size), $left['groups'], $now, $run)['left_out'] === 0) {
                    $fits = $size;
                    break;
                }
            }
        }

        return ['people' => $left['people'], 'estimated' => $left['estimated'], 'fits_with' => $fits, 'per_day' => $run['cap']] + $result;
    }

    /**
     * De dónde parte: la tanda que está abierta, lo que ya salió en las últimas 24 horas y en qué va la prueba A/B.
     *
     * @return array{opened_at: CarbonImmutable|null, sent: int, cap: int|null, recent: array<int, int>, warmup: array<string, int>|null, ab: array{sent: int, needed: int|null, decides_at: int|null, deadline: int|null, wait: int}|null}
     */
    private function start(Workspace $workspace, Campaign $campaign, CarbonImmutable $now): array
    {
        $running = $campaign->started_at !== null;
        $account = DailyRoom::account($campaign);
        $cap = DailyRoom::perDay($campaign, $account);
        $opened = $running && isset($campaign->pace_state['batch']['at']) ? CarbonImmutable::parse((string) $campaign->pace_state['batch']['at'])->utc() : null;
        $recent = [];
        if ($running && $cap !== null) {
            foreach (DB::table('messages')->where('workspace_id', $workspace->id)->where('campaign_id', $campaign->id)->where('created_at', '>', $now->subDay())
                ->selectRaw("DATE_FORMAT(created_at, '%Y-%m-%d %H:%i:00') AS at, COUNT(*) AS n")->groupBy('at')->orderBy('at')->get() as $row) {
                $recent[CarbonImmutable::parse((string) $row->at, 'UTC')->getTimestamp()] = (int) $row->n;
            }
        }
        $ab = null;
        if ($campaign->hasAbTest() && $campaign->winner_variant === null) {
            $wait = max(1, (int) ($campaign->ab_config['wait_hours'] ?? 4));
            $sample = $running ? CampaignSender::sample($campaign, $wait) : null;
            $ab = ['sent' => $sample['sent'] ?? 0, 'needed' => $sample['needed'] ?? null, 'decides_at' => ($sample['decides_at'] ?? null)?->getTimestamp(),
                'deadline' => ($sample['deadline'] ?? null)?->getTimestamp(), 'wait' => $wait];
        }

        return [
            'opened_at' => $opened,
            'sent' => $opened === null ? 0 : CampaignPace::sentSince($campaign->id, $opened),
            'cap' => $cap,
            'recent' => $recent,
            'warmup' => DailyRoom::warmupDays($campaign, $account, $now),
            'ab' => $ab,
        ];
    }

    /**
     * @param  list<Group>  $groups
     * @param  array{opened_at: CarbonImmutable|null, sent: int, cap: int|null, recent: array<int, int>, warmup: array<string, int>|null, ab: array{sent: int, needed: int|null, decides_at: int|null, deadline: int|null, wait: int}|null}  $run
     * @return Run
     */
    private function run(Workspace $workspace, Campaign $campaign, Pace $pace, array $groups, CarbonImmutable $now, array $run): array
    {
        $tz = BusinessHours::timezone($workspace);
        $people = array_column($groups, 'people'); // los que van quedando de cada grupo
        $left = array_sum($people);
        $open = array_column(array_filter($groups, fn (array $g): bool => ! $g['held'] && ! $g['plain']), 'people'); // la muestra de la prueba A/B
        $ab = $run['ab'];
        $needed = $ab === null ? 0 : ($ab['needed'] ?? (int) ceil(array_sum($open) * CampaignSender::AB_SAMPLE_OUT));
        // Cuándo se sueltan los que esperan la versión ganadora: ya, si la prueba terminó; null mientras no le llegue a nadie de la muestra.
        $releases = $ab === null ? 0 : ($ab['decides_at'] ?? $ab['deadline']);
        $measured = $ab === null || $ab['decides_at'] !== null;
        $sampleOut = $ab['sent'] ?? 0;
        $waitsFor = null;
        $hours = $pace->schedule($workspace);
        /** @var array<int, array{0: int, 1: int, 2: int}> $legal la franja legal de cada grupo (la abierta o la que sigue) y desde cuándo se buscó */
        $legal = [];
        $schedule = [0, 0];
        $sent = $run['recent'];
        $warmup = $run['warmup'];
        $because = $days = [];
        $first = $last = $firstWaits = null;
        $batches = 0;
        $end = $now->addDays(self::HORIZON_DAYS)->getTimestamp();
        $until = $campaign->send_until?->getTimestamp();
        $t = $now->getTimestamp();
        // `$room` y `$next`: lo que le falta a la tanda abierta y cuándo se abre la siguiente (null: todavía no se ha abierto ninguna).
        $room = $pace->size;
        $next = null;
        if ($run['opened_at'] !== null && ($after = $pace->nextAfter($run['opened_at']))->greaterThan($now)) {
            $room = max(0, $pace->size - $run['sent']);
            $next = $after->getTimestamp();
        }
        while ($left > 0 && $t <= $end) {
            if ($next !== null && ($room < 1 || $t >= $next)) {
                $waitsFor = $t < $next ? 'between' : $waitsFor;
                $t = max($t, $next);
                [$room, $next] = [$pace->size, null];
            }
            if ($until !== null && $t > $until) {
                break;
            }
            // El horario del ritmo.
            if ($hours !== null && $t >= $schedule[1]) {
                $schedule = self::scheduleAt($workspace, $hours, $t);
            }
            if ($hours !== null && $t < $schedule[0]) {
                $because['hours'] = true;
                $waitsFor = 'hours';
                $t = $schedule[0];

                continue;
            }
            // A quiénes les toca: ya es su hora, en su país se puede y no esperan la versión ganadora.
            $eligible = [];
            $soon = null;
            foreach ($groups as $i => $g) {
                if ($people[$i] < 1 || ($g['held'] && $releases === null)) {
                    continue;
                }
                $from = max($t, $g['at']->getTimestamp(), $g['held'] ? (int) $releases : 0);
                if (! isset($legal[$i]) || $from >= $legal[$i][1] || $from < $legal[$i][2]) {
                    $legal[$i] = [...self::legalAt($g['country'], $g['timezone'], $from), $from];
                }
                $at = max($from, $legal[$i][0]);
                if ($at <= $t) {
                    $eligible[] = $i;
                } elseif ($soon === null || $at < $soon[0]) {
                    $soon = [$at, $g['held'] && $at === $releases ? 'ab' : 'legal'];
                }
            }
            if ($eligible === []) {
                if ($soon === null) {
                    $releases = $t; // a nadie de la muestra se le puede escribir: no hay nada que esperar

                    continue;
                }
                $because[$soon[1]] = true;
                $waitsFor = $soon[1];
                $t = $soon[0];

                continue;
            }
            // Primero a quienes se les acaba antes la hora permitida, como `CampaignPace::firstToClose`. Los del mensaje sin cupón salen
            // mezclados con la muestra de la prueba A/B: contarlos primero no adelanta la espera de la prueba.
            usort($eligible, fn (int $a, int $b): int => [$legal[$a][1], ! $groups[$a]['plain'], $a] <=> [$legal[$b][1], ! $groups[$b]['plain'], $b]);
            $take = min($room, $left);
            // El tope de personas por día del número: 24 horas corridas.
            if ($run['cap'] !== null) {
                $sent = array_filter($sent, fn (int $at): bool => $at > $t - 86400, ARRAY_FILTER_USE_KEY);
                $free = $run['cap'] - array_sum($sent);
                if ($free < 1) {
                    $because['limit'] = true;
                    $waitsFor = 'limit';
                    $t = (int) array_key_first($sent) + 86400;

                    continue;
                }
                $take = min($take, $free);
            }
            // El de un dominio de correo nuevo: por día del calendario.
            $date = gmdate('Y-m-d', $t);
            if (isset($warmup[$date])) {
                if ($warmup[$date] < 1) {
                    $because['warmup'] = true;
                    $waitsFor = 'warmup';
                    $t = intdiv($t, 86400) * 86400 + 86400;

                    continue;
                }
                $take = min($take, $warmup[$date]);
            }
            $out = 0;
            foreach ($eligible as $i) {
                $n = min($take - $out, $people[$i]);
                $people[$i] -= $n;
                $out += $n;
                $sampleOut += $groups[$i]['held'] || $groups[$i]['plain'] ? 0 : $n;
                if ($out >= $take) {
                    break;
                }
            }
            if ($next === null) {
                $next = intdiv($t, 60) * 60 + $pace->every * 60;
                $batches++;
            }
            if ($first === null) {
                [$first, $firstWaits] = [$t, $t > $now->getTimestamp() ? $waitsFor : null];
            }
            $last = $t;
            $left -= $out;
            $room -= $out;
            $day = CarbonImmutable::createFromTimestampUTC($t)->setTimezone($tz)->toDateString();
            $days[$day] = ($days[$day] ?? 0) + $out;
            $sent[$t] = ($sent[$t] ?? 0) + $out;
            if (isset($warmup[$date])) {
                $warmup[$date] -= $out;
            }
            if ($ab !== null && ! $measured) {
                $releases ??= $first + (CampaignSender::AB_MAX_HOURS + $ab['wait']) * 3600;
                if ($sampleOut >= $needed) {
                    [$releases, $measured] = [min($releases, $t + $ab['wait'] * 3600), true];
                }
            }
        }
        $tooLong = $left > 0 && $t > $end;
        $iso = fn (?int $at): ?string => $at === null ? null : CarbonImmutable::createFromTimestampUTC($at)->toIso8601String();

        return [
            'starts_at' => $iso($first),
            'ends_at' => $tooLong ? null : $iso($last),
            'batches' => $batches,
            'days' => array_map(fn (string $date): array => ['date' => $date, 'people' => $days[$date]], array_slice(array_keys($days), 0, self::DAYS)),
            'left_out' => $tooLong ? 0 : $left,
            'because' => array_keys($because),
            'waits_for' => $firstWaits,
            'closed_days' => $first === null || $last === null || $groups === [] ? [] : self::closedDays($workspace, max($now->getTimestamp(), min(array_map(fn (array $g): int => $g['at']->getTimestamp(), $groups))), $last),
            'too_long' => $tooLong,
        ];
    }

    /**
     * La franja legal abierta en ese momento, o la que sigue: desde y hasta cuándo.
     *
     * @return array{0: int, 1: int}
     */
    private static function legalAt(string $country, ?string $timezone, int $t): array
    {
        $open = LegalWindow::nextOpen($country, CarbonImmutable::createFromTimestampUTC($t), $timezone);

        return [$open->getTimestamp(), LegalWindow::closing($country, $open, $timezone)?->getTimestamp() ?? $open->getTimestamp() + 3600];
    }

    /**
     * Lo mismo con el horario del ritmo. Si no vuelve a abrir, se da por abierto: no se deja a nadie esperando para siempre.
     *
     * @param  array<string, string|bool|null>  $hours
     * @return array{0: int, 1: int}
     */
    private static function scheduleAt(Workspace $workspace, array $hours, int $t): array
    {
        $at = CarbonImmutable::createFromTimestampUTC($t);
        $open = BusinessHours::isOpen($workspace, $hours, $at) ? $at : BusinessHours::nextOpening($workspace, $hours, $at);
        if ($open === null) {
            return [$t, $t + 86400];
        }

        return [$open->getTimestamp(), BusinessHours::closing($workspace, $hours, $open)?->getTimestamp() ?? $open->getTimestamp() + 3600];
    }

    /**
     * Los domingos y festivos del país del negocio que caen entre el inicio y el final, para decirlos (como mucho seis). El inicio es la fecha
     * elegida, no hoy (0.94.0): una campaña programada para enero no nombra la Navidad.
     *
     * @return list<array{date: string, holiday: string|null}>
     */
    private static function closedDays(Workspace $workspace, int $from, int $to): array
    {
        $country = strtoupper((string) ($workspace->country ?: 'CO'));
        $tz = LegalWindow::timezoneFor($country, $workspace->timezone);
        $day = CarbonImmutable::createFromTimestampUTC($from)->setTimezone($tz)->startOfDay();
        $last = CarbonImmutable::createFromTimestampUTC($to)->setTimezone($tz)->startOfDay();
        $out = [];
        while ($day->lessThanOrEqualTo($last) && count($out) < 6) {
            $holiday = Holidays::forYear($country, (int) $day->year)[$day->format('Y-m-d')] ?? null;
            if ($holiday !== null || (LegalWindow::windowsFor($country)[$day->dayOfWeekIso] ?? null) === null) {
                $out[] = ['date' => $day->format('Y-m-d'), 'holiday' => $holiday];
            }
            $day = $day->addDay();
        }

        return $out;
    }
}
