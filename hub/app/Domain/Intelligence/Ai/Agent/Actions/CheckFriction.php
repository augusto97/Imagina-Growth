<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestResult;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentFrictions;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentTests;
use App\Domain\Intelligence\Ai\Agent\Support\FrictionWords;
use App\Domain\Intelligence\Ai\Agent\Support\TaughtAnswers;
use App\Domain\Knowledge\Actions\IndexKnowledgeSource;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «¿La probamos con 3 de esos chats?» (0.89.0, docs/diseno/se-mantiene-solo.md §6): lo que contestaría ahora la IA, con el agente que atiende
 * hoy, a lo que preguntaron esas personas. Usa las pruebas del agente (`StartAgentTestRun` → `RunAgentTestCase` → `SalesAgent::sandbox`): no le
 * escribe a nadie, no le pregunta nada al equipo y no toca ventas, etiquetas ni pedidos.
 *
 * Los casos son sueltos (`AgentTestCase::TRIAL`): no aparecen entre las pruebas del negocio ni cuentan en su tope, y se purgan con su corrida.
 * Gasta la IA del negocio: nada corre sin que la persona lo pida, y dos clics no gastan dos veces.
 */
final class CheckFriction
{
    /** Con cuántos chats se prueba. */
    public const CHATS = 3;

    /** Cuánto de la respuesta se le pide al juez, sin la frase que la presenta. */
    private const EXPECTED_MAX = 240;

    public function __construct(
        private readonly AgentFrictions $frictions,
        private readonly DraftAgentTestCase $draft,
        private readonly StartAgentTestRun $runs,
        private readonly IndexKnowledgeSource $index,
    ) {}

    /** Con cuántos chats se prueba su respuesta, o se probará cuando la tenga: 0 si la dejó para su equipo, si la descartó o si ya no quedan chats. */
    public function chats(AgentQuestion $question): int
    {
        return $question->status === 'pending' || self::taught($question) ? count($this->frictions->latestTurns($question->workspace_id, $question, self::CHATS)) : 0;
    }

    /** @return array<string, mixed> cómo va, como `last` */
    public function start(Workspace $workspace, AgentQuestion $question, string $userId): array
    {
        try {
            return Cache::lock('igr-agent:friction-check:'.$question->id, 60)->block(15, function () use ($workspace, $question, $userId): array {
                $question->refresh();
                if (! self::taught($question) || ! TaughtAnswers::locate($question)) {
                    throw ValidationException::withMessages(['check' => __('Contesta primero la pregunta y después la probamos.')]);
                }
                $going = $this->run($question);
                if ($going === null || $going->finished()) {
                    $going = $this->begin($workspace, $question, $userId);
                }

                return self::present($going->refresh());
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['check' => __('La estamos preparando. Espera un momento.')]);
        }
    }

    /** @return array<string, mixed>|null la última prueba de esta pregunta */
    public function last(AgentQuestion $question): ?array
    {
        $run = $this->run($question);

        return $run === null ? null : self::present($run);
    }

    private function run(AgentQuestion $question): ?AgentTestRun
    {
        $run = $question->check_run_id === null ? null : AgentTestRun::query()->where('workspace_id', $question->workspace_id)->whereKey($question->check_run_id)->first();
        if ($run !== null) {
            AgentTests::expireStale($run);
        }

        return $run;
    }

    private function begin(Workspace $workspace, AgentQuestion $question, string $userId): AgentTestRun
    {
        // Lo recién guardado se lee en la cola: aquí se lee ya, o la prueba no lo encontraría.
        $source = $question->saved_as !== 'faq' ? null : KnowledgeSource::query()->where('workspace_id', $workspace->id)->whereKey($question->result_id)->where('status', KnowledgeSource::STATUS_PROCESSING)->first();
        if ($source !== null) {
            $this->index->handle($source);
        }
        $asked = $this->asked($workspace, $question);
        if ($asked === []) {
            throw ValidationException::withMessages(['check' => __('Ya no quedan chats con esa pregunta para probarla.')]);
        }

        return DB::transaction(function () use ($workspace, $question, $userId, $asked): AgentTestRun {
            $criterion = ['kind' => 'must', 'text' => __('Responder de acuerdo con esto: «:text»', ['text' => mb_strimwidth((string) preg_replace('/\s+/u', ' ', (string) $question->answer), 0, self::EXPECTED_MAX, '…')])];
            $cases = array_map(fn (array $chat): string => AgentTestCase::query()->create([
                'workspace_id' => $workspace->id, 'name' => mb_strimwidth((string) end($chat['messages']), 0, 80, '…'), 'messages' => $chat['messages'], 'criteria' => [$criterion], 'situation' => $chat['situation'],
                // Lo que se enseñó como respuesta lo contesta él; una regla puede decir justamente que pase el chat.
                'expect' => ['handoff' => $question->saved_as === 'lesson' ? null : false, 'procedure' => null, 'tools' => []],
                'status' => AgentTestCase::TRIAL, 'origin' => 'chat', 'source_conversation_id' => $chat['chat'], 'created_by' => $userId, 'updated_by' => $userId,
            ])->publicId(), $asked);
            $run = $this->runs->handle($workspace, 'published', $cases, AgentTestRun::FRICTION, $userId);
            $question->forceFill(['check_run_id' => $run->id])->save();

            return $run;
        });
    }

    /**
     * Lo que preguntaron en esos chats, sin nombres ni datos: los más nuevos, y mejor si lo dijeron distinto.
     *
     * @return list<array{chat: string, messages: list<string>, situation: array<string, string>}>
     */
    private function asked(Workspace $workspace, AgentQuestion $question): array
    {
        $ids = $this->frictions->latestTurns($workspace->id, $question, self::CHATS * 4);
        $turns = AgentTurn::query()->whereIn('id', $ids)->orderByDesc('id')->get(['id', 'conversation_id', 'inbound_message_id', 'ai_agent_id']);
        $several = AgentConfig::published($workspace->id)->agents !== [];
        $new = [];
        $same = [];
        foreach ($turns as $turn) {
            $chat = Conversation::query()->where('workspace_id', $workspace->id)->whereKey($turn->conversation_id)->first();
            if ($chat === null || count($new) === self::CHATS) {
                continue;
            }
            try {
                $draft = $this->draft->fromChat($chat, $turn->inbound_message_id);
            } catch (ValidationException) {
                continue;
            }
            // Un mensaje es una respuesta de la IA: va la pregunta sola y, si no se entiende («¿y a Cali?»), con lo que escribió antes.
            $last = (string) end($draft['messages']);
            $messages = count(FrictionWords::stems($last)) >= 2 ? [$last] : array_slice($draft['messages'], -2);
            $agent = $several ? ['agent' => AgentProfile::query()->where('workspace_id', $workspace->id)->whereKey($turn->ai_agent_id)->value('key') ?? AgentProfile::MAIN] : [];
            $row = ['chat' => $chat->id, 'messages' => $messages, 'situation' => $draft['situation'] + $agent];
            $words = KnowledgeText::normalize(implode(' ', $messages));
            isset($new[$words]) ? $same[] = $row : $new[$words] = $row;
        }

        return array_slice([...array_values($new), ...$same], 0, self::CHATS);
    }

    /** @return array<string, mixed> */
    private static function present(AgentTestRun $run): array
    {
        $results = AgentTestResult::query()->where('run_id', $run->id)->get()->keyBy('case_id');
        $items = [];
        foreach ($run->case_ids as $id) {
            $result = $results->get($id);
            if ($result !== null) {
                $items[] = self::item($result);
            }
        }

        return [
            'status' => $run->finished() ? $run->status : 'running', 'total' => $run->cases_total, 'items' => $items,
            'ok' => count(array_filter($items, fn (array $i): bool => $i['result'] === 'ok')), 'at' => $run->created_at?->toIso8601String(),
        ];
    }

    /** @return array{asked: string, said: string, result: 'ok'|'off'|'passed'|'asks'|'error', why: string|null} */
    private static function item(AgentTestResult $result): array
    {
        $said = ['content' => '', 'status' => null, 'asks' => []];
        $asked = [];
        foreach ((array) ($result->transcript ?? []) as $line) {
            if (($line['role'] ?? '') === 'user') {
                $asked[] = (string) ($line['content'] ?? '');
            } else {
                $said = $line + ['status' => null, 'asks' => []];
            }
        }
        $why = trim((string) (((array) ($result->verdicts ?? []))[0]['reason'] ?? ''));

        return [
            'asked' => implode("\n", $asked), 'said' => trim((string) $said['content']),
            'result' => match (true) {
                $result->status === 'error' => 'error', $said['status'] === 'handoff' && $result->status !== 'pass' => 'passed', $result->status === 'pass' => 'ok', $said['asks'] !== [] => 'asks', default => 'off',
            },
            'why' => $result->status === 'fail' && $why !== '' ? $why : null,
        ];
    }

    private static function taught(AgentQuestion $question): bool
    {
        return $question->status === 'answered' && $question->saved_as !== 'handoff' && trim((string) $question->answer) !== '';
    }
}
