<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Actions\CorrectReply;
use App\Domain\Intelligence\Ai\Agent\Http\AgentProposalController;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestResult;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTraining;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTrainingMessage;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * La corrección de una respuesta de la IA, como la ve quien abre ese mensaje en el chat (0.87.0, inteligencia.md §6.25; la hace
 * `CorrectReply`). Quien administra el agente ve qué cambió, la prueba y cómo salió la comprobación; los demás, quién la corrigió, cuándo
 * y si ya está aplicada (y, si la mandaron ellos, sus cambios).
 *
 * La comprobación dice qué **empeoró**: una prueba que salió bien la última vez, antes de la corrección, y ahora falla. La que ya fallaba
 * o la que nunca se había probado se dicen aparte: no son culpa de este cambio.
 */
final class ReplyCorrection
{
    /** La última corrección de esa respuesta, si sigue en pie: aplicada o en revisión. */
    public static function of(AgentTurn $turn): ?AgentTrainingMessage
    {
        $id = PrefixedId::decode(AgentTrainingMessage::ID_PREFIX, (string) (((array) ($turn->validation ?? []))['taught_training'] ?? ''));

        return $id !== null ? AgentTrainingMessage::query()->where('workspace_id', $turn->workspace_id)->whereKey($id)->whereIn('change_status', ['applied', 'sent'])->first() : null;
    }

    /** @return array<string, mixed> */
    public static function present(Workspace $workspace, AgentTrainingMessage $message, string $userId, bool $manages): array
    {
        $author = (string) AgentTraining::query()->where('workspace_id', $workspace->id)->whereKey($message->training_id)->value('user_id');
        $mine = $author === $userId;
        $names = DB::table('users')->whereIn('id', array_filter([$author, $message->undone_by]))->pluck('name', 'id');
        $name = fn (?string $id): ?string => $id !== null && is_string($names[$id] ?? null) ? $names[$id] : null;
        $rows = $message->undo['rows'] ?? array_map(fn (array $row): array => ['before' => null] + $row, AgentProposalController::changeRows($workspace, (array) ($message->changes ?? [])));

        return [
            'id' => $message->publicId(), 'status' => $message->change_status, 'mine' => $mine,
            'by' => $name($author), 'at' => ($message->resolved_at ?? $message->created_at)?->toIso8601String(),
            'undone_by' => $name($message->undone_by), 'undone_at' => $message->undone_at?->toIso8601String(),
            'changes' => $manages || $mine ? $rows : [],
            ...($manages ? self::forManager($message) : ['can_undo' => false, 'test' => null, 'check' => null]),
        ];
    }

    /**
     * Lo que costaría comprobar, para decirlo antes: las otras pruebas activas, cuántas caben y si hoy se puede.
     *
     * @return array{others: int, own: bool, per_run: int, runs_left: int, ai: bool}
     */
    public static function tests(Workspace $workspace, ?AgentTrainingMessage $correction, AiGateway $ai): array
    {
        // La prueba que ya tiene esa respuesta por una corrección de antes: es la misma, no una más.
        $own = $correction?->test_case_id;
        $active = AgentTestCase::query()->where('workspace_id', $workspace->id)->where('status', 'active')->pluck('id');

        return [
            'others' => $active->reject(fn ($id): bool => $id === $own)->count(), 'own' => $active->contains($own),
            'per_run' => AgentTests::perRun(),
            'runs_left' => max(0, (int) config('igr-ai.tests.daily_runs', 20) - AgentTestRun::query()->where('workspace_id', $workspace->id)->where('created_at', '>=', Carbon::now()->subDay())->count()),
            'ai' => $ai->available($workspace->id),
        ];
    }

    /** Esa persona ya vio cómo salió la comprobación: no hace falta avisarle (`TellCorrectionResult`). */
    public static function markSeen(string $workspaceId, string $runId, string $userId): void
    {
        Cache::put(self::seenKey($workspaceId, $runId, $userId), 1, 86400);
    }

    public static function wasSeen(AgentTestRun $run, string $userId): bool
    {
        return Cache::has(self::seenKey($run->workspace_id, $run->id, $userId));
    }

    private static function seenKey(string $workspaceId, string $runId, string $userId): string
    {
        return 'ws:'.$workspaceId.':agent-correction-seen:'.$runId.':'.$userId;
    }

    /** @return array{can_undo: bool, test: array{id: string, name: string}|null, check: array<string, mixed>|null} */
    private static function forManager(AgentTrainingMessage $message): array
    {
        $case = $message->test_case_id !== null ? AgentTestCase::query()->where('workspace_id', $message->workspace_id)->whereKey($message->test_case_id)->first() : null;
        $run = $message->change_status === 'applied' && $message->test_run_id !== null ? AgentTestRun::query()->where('workspace_id', $message->workspace_id)->whereKey($message->test_run_id)->first() : null;

        return ['can_undo' => CorrectReply::undoOf($message) !== null, 'test' => $case !== null ? ['id' => $case->publicId(), 'name' => $case->name] : null,
            'check' => $run !== null ? self::check($run, $message->test_case_id) : null];
    }

    /**
     * @return array{id: string, status: string, total: int, done: int, own: array<string, mixed>|null, broken: list<array<string, mixed>>, still: list<array<string, mixed>>, first: list<array<string, mixed>>, errors: int}
     */
    public static function check(AgentTestRun $run, ?string $ownId): array
    {
        AgentTests::expireStale($run);
        $results = AgentTestResult::query()->where('workspace_id', $run->workspace_id)->where('run_id', $run->id)->where('target', 'published')->get(['id', 'case_id', 'status']);
        // Lo que respondió y por qué falló (va cifrado): solo de la prueba de esta respuesta y de las que fallan.
        $wanted = $results->filter(fn (AgentTestResult $r): bool => $r->case_id === $ownId || ($r->status === 'fail' && $run->finished()));
        $detail = $wanted->isEmpty() ? collect() : AgentTestResult::query()->where('workspace_id', $run->workspace_id)->whereIn('id', $wanted->pluck('id'))->orderBy('id')->get();
        $others = fn (AgentTestResult $r): bool => $r->case_id !== $ownId;

        return [
            'id' => $run->publicId(), 'status' => $run->finished() ? $run->status : 'running', 'total' => $run->cases_total, 'done' => $results->count(),
            'own' => $ownId !== null && in_array($ownId, $run->case_ids, true) ? self::own($detail->first(fn (AgentTestResult $r): bool => ! $others($r))) : null,
            ...self::failing($run, $run->finished() ? $detail->filter($others) : collect()), 'errors' => $results->filter($others)->where('status', 'error')->count(),
        ];
    }

    /**
     * @param  Collection<array-key, AgentTestResult>  $failed
     * @return array{broken: list<array<string, mixed>>, still: list<array<string, mixed>>, first: list<array<string, mixed>>}
     */
    private static function failing(AgentTestRun $run, Collection $failed): array
    {
        $lists = ['broken' => [], 'still' => [], 'first' => []];
        $cases = $failed->isEmpty() ? collect() : AgentTestCase::query()->where('workspace_id', $run->workspace_id)->whereIn('id', $failed->pluck('case_id'))->get(['id', 'name'])->keyBy('id');
        foreach ($failed as $result) {
            $case = $cases->get($result->case_id);
            $before = ($run->baseline ?? [])[$result->case_id] ?? null;
            $lists[match ($before['status'] ?? null) {
                'pass' => 'broken', 'fail' => 'still', default => 'first',
            }][] = ['id' => $case?->publicId(), 'name' => $case->name ?? __('Caso borrado'), 'before_at' => $before['at'] ?? null, 'why' => self::why($result)];
        }

        return $lists;
    }

    /** @return array{status: string, reply: string|null, why: array<string, mixed>|null} */
    private static function own(?AgentTestResult $result): array
    {
        $said = array_filter((array) ($result->transcript ?? []), fn (array $m): bool => $m['role'] === 'assistant' && trim($m['content']) !== '');

        return ['status' => $result->status ?? 'waiting', 'reply' => $said !== [] ? $said[array_key_last($said)]['content'] : null, 'why' => $result?->status === 'fail' ? self::why($result) : null];
    }

    /**
     * Lo primero que no cumplió: lo que esperaba con el motivo del juez, o lo que se revisa sin IA (`check`, con sus textos en el panel).
     *
     * @return array{text?: string, kind?: string, reason?: string, check?: string, expected?: mixed}|null
     */
    private static function why(AgentTestResult $result): ?array
    {
        foreach ((array) ($result->verdicts ?? []) as $v) {
            if ($v['pass'] !== true) {
                return ['text' => $v['text'], 'kind' => $v['kind'], 'reason' => $v['reason']];
            }
        }
        foreach ((array) ($result->checks ?? []) as $c) {
            if ($c['pass'] !== true) {
                return ['check' => $c['check'], 'expected' => $c['expected']];
            }
        }

        return null;
    }
}
