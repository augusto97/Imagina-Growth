<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents;

use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Lo normal para ese día y esa hora (0.93.0): cuántas personas escribieron por lo mismo a esta hora en los últimos siete días y este mismo día de
 * las últimas cuatro semanas. Se leen los mensajes de esas horas solo si hay un grupo que comparar, una vez por revisión, y lo que da se
 * recuerda media hora: lo de siempre no se vuelve a contar cada cinco minutos.
 */
final class UsualVolume
{
    private const DAYS = [1, 2, 3, 4, 5, 6, 7, 14, 21, 28];

    private const REMEMBER_SECONDS = 1800;

    /** Con menos personas que estas entre todas esas horas no se sabe qué parte pregunta por algo. */
    private const ENOUGH_WRITERS = 30;

    /** @var array<int, array<string, Writer>>|null las horas ya leídas en esta revisión, por cuántos días atrás */
    private ?array $windows = null;

    public function __construct(private readonly IncidentWindow $window) {}

    public function of(Workspace $workspace, IncidentGroup $group, CarbonImmutable $now): Usual
    {
        /** @var array{0: float, 1: int, 2: float, 3: int} $found */
        $found = Cache::remember(RedisKey::for($workspace->id, 'incidents:usual:'.$group->key()), self::REMEMBER_SECONDS, fn (): array => $this->count($workspace, $group, $now));

        return new Usual(...$found);
    }

    /** @return array{0: float, 1: int, 2: float, 3: int} */
    private function count(Workspace $workspace, IncidentGroup $group, CarbonImmutable $now): array
    {
        $this->windows ??= $this->read($workspace, $now);
        $people = [];
        $all = 0;
        foreach ($this->windows as $days => $writers) {
            $people[$days] = count(array_filter($writers, fn (Writer $w): bool => IncidentGroups::belongs($w->words, $group->words)));
            $all += count($writers);
        }
        if ($people === []) {
            return [0.0, 0, 0.0, 0];
        }
        $average = fn (array $days): float => $days === [] ? 0.0 : array_sum($days) / count($days);
        // El mismo día de la semana o los días de al lado: el que tenga más. Un lunes se compara con los lunes.
        $sameDay = array_intersect_key($people, [7 => 1, 14 => 1, 21 => 1, 28 => 1]);

        return [round(max($average($sameDay), $average(array_diff_key($people, $sameDay))), 2), max($people), $all >= self::ENOUGH_WRITERS ? round(array_sum($people) / $all, 4) : 0.0, count($people)];
    }

    /** @return array<int, array<string, Writer>> solo las horas en las que el negocio ya recibía mensajes */
    private function read(Workspace $workspace, CarbonImmutable $now): array
    {
        $since = Message::query()->where('direction', 'in')->orderBy('created_at')->value('created_at');
        $since = $since === null ? null : CarbonImmutable::parse((string) $since, 'UTC');
        $local = $now->setTimezone(BusinessHours::timezone($workspace));
        $out = [];
        foreach (self::DAYS as $days) {
            // En la hora del negocio: las 9 de la mañana son las 9 aunque allá cambie la hora.
            $to = $local->subDays($days)->utc();
            if ($since !== null && $to->subMinutes(IncidentWindow::MINUTES)->greaterThanOrEqualTo($since)) {
                $out[$days] = $this->window->before($to->subMinutes(IncidentWindow::MINUTES), $to);
            }
        }

        return $out;
    }
}
