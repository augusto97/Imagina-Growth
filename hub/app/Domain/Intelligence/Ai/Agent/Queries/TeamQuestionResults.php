<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Queries;

use App\Domain\Inbox\Support\ResponseClock;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Lo que la IA le preguntó al equipo en un periodo (0.87.0, docs/diseno/agente-pregunta-equipo.md §2): cuántas preguntas, cuántas
 * contestaron, en cuánto tiempo (la mediana, sin las horas en que el negocio está cerrado) y en cuántos chats la IA dio la respuesta
 * sin tener que pasarlos. Pedir permiso para hacer algo (0.90.0) no es una pregunta: no cuenta aquí.
 */
final class TeamQuestionResults
{
    /** Las más recientes con las que se saca la mediana. */
    private const SAMPLES = 500;

    /**
     * @param  string|false|null  $agentId  lo de `AgentBreakdown::resolve()`: solo las de ese agente
     * @return array{asked: int, answered: int, median_minutes: float|null, kept: int}
     */
    public function handle(Workspace $workspace, CarbonImmutable $from, string|false|null $agentId = false): array
    {
        $rows = fn (): Builder => TeamQuestion::query()->where('workspace_id', $workspace->id)->where('kind', 'question')->where('created_at', '>=', $from->utc())
            ->when($agentId !== false, fn (Builder $q) => $q->whereIn('turn_id', AgentBreakdown::filter(AgentTurn::query()->where('created_at', '>=', $from->utc()), $agentId)->select('id')));
        $row = $rows()->toBase()->selectRaw("COUNT(*) AS asked, SUM(status = 'answered') AS answered, COUNT(DISTINCT CASE WHEN outcome = 'told' THEN conversation_id END) AS kept")->first();
        $answered = (int) ($row->answered ?? 0);

        return ['asked' => (int) ($row->asked ?? 0), 'answered' => $answered, 'median_minutes' => $answered > 0 ? self::median($workspace, $rows()) : null, 'kept' => (int) ($row->kept ?? 0)];
    }

    /** @param  Builder<TeamQuestion>  $rows */
    private static function median(Workspace $workspace, Builder $rows): ?float
    {
        $seconds = [];
        foreach ($rows->where('status', 'answered')->whereNotNull('answered_at')->orderByDesc('id')->limit(self::SAMPLES)->get(['id', 'created_at', 'answered_at']) as $q) {
            if ($q->created_at !== null && $q->answered_at !== null) {
                $seconds[] = ResponseClock::openTime($workspace, CarbonImmutable::instance($q->created_at), CarbonImmutable::instance($q->answered_at));
            }
        }
        sort($seconds);
        $n = count($seconds);
        if ($n === 0) {
            return null;
        }
        $middle = intdiv($n, 2);

        return round(($n % 2 === 1 ? $seconds[$middle] : ($seconds[$middle - 1] + $seconds[$middle]) / 2) / 60, 1);
    }
}
