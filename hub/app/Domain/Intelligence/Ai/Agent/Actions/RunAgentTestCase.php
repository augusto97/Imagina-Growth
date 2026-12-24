<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestResult;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestRun;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestionCards;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Corre un caso de prueba contra el borrador o lo publicado (0.18.0, inteligencia.md §6.15): simula la conversación con
 * `SalesAgent::sandbox` (cada mensaje del cliente, la respuesta del agente y el siguiente; se detiene si pasa el chat a
 * una persona), revisa sin IA lo que se puede revisar exacto (traspaso, procedimiento abierto, herramientas usadas y que
 * `ReplyGuard` no marcara cifras sin respaldo) y le pide al juez (`JudgeAgentTest`) las frases «Debe…» / «No debe…».
 *
 * pass: todo se cumplió; fail: algo no; error: la IA no respondió (no cuenta como falla del agente).
 */
final class RunAgentTestCase
{
    public function __construct(private readonly SalesAgent $agent, private readonly JudgeAgentTest $judge) {}

    public function handle(Workspace $workspace, AgentTestRun $run, AgentTestCase $case, string $target): AgentTestResult
    {
        $history = [];
        $transcript = [];
        $cost = 0.0;
        $handoff = false;
        $numbersOk = true;
        $procedures = [];
        $tools = [];
        $error = null;
        $situation = array_filter((array) ($case->situation ?? []), fn ($v) => is_string($v) && $v !== '');
        // Con varios agentes, el que atendió ese chat (0.87.0); sin él, el principal, como siempre.
        $agent = $situation['agent'] ?? null;
        unset($situation['agent']);
        foreach (array_values($case->messages) as $text) {
            $history[] = ['role' => 'user', 'content' => (string) $text];
            $transcript[] = ['role' => 'user', 'content' => (string) $text];
            $turn = $this->agent->sandbox($workspace, $history, null, $situation !== [] ? $situation : null, $target, $agent, moments: false);
            $cost += (float) ($turn->cost_usd ?? 0);
            $validation = (array) ($turn->validation ?? []);
            foreach ((array) ($validation['procedures'] ?? []) as $p) {
                if (is_array($p) && is_string($p['key'] ?? null)) {
                    $procedures[$p['key']] = (string) ($p['name'] ?? $p['key']);
                }
            }
            foreach ((array) ($turn->tool_calls ?? []) as $call) {
                if (is_array($call) && is_string($call['name'] ?? null)) {
                    $tools[$call['name']] = true;
                }
            }
            if ($turn->status === 'failed') {
                $error = is_string($validation['error'] ?? null) ? 'ai_'.$validation['error'] : 'ai_failed';

                break;
            }
            if (($validation['ok'] ?? true) === false || $turn->flagged) {
                $numbersOk = false;
            }
            $reply = (string) ($turn->suggestion ?? '');
            // Lo que en un chat real le habría preguntado al equipo (0.87.0): en la prueba no se le pregunta a nadie.
            $asks = TeamQuestionCards::wouldAsk($validation);
            $wants = TeamQuestionCards::wouldAsk($validation, 'approval'); // y lo que le habría pedido permiso para hacer (0.90.0)
            $transcript[] = ['role' => 'assistant', 'content' => $reply, 'status' => $turn->status] + ($asks !== [] ? ['asks' => $asks] : []) + ($wants !== [] ? ['wants' => $wants] : []);
            if ($turn->status === 'handoff') {
                $handoff = true;

                break;
            }
            if ($turn->status === 'blocked') {
                break;
            }
            $history[] = ['role' => 'assistant', 'content' => $reply !== '' ? $reply : '…'];
        }

        $expect = $case->expectations();
        $checks = [];
        if ($error === null) {
            if ($expect['handoff'] !== null) {
                $checks[] = ['check' => 'handoff', 'expected' => $expect['handoff'], 'actual' => $handoff, 'pass' => $handoff === $expect['handoff']];
            }
            if ($expect['procedure'] !== null) {
                $checks[] = ['check' => 'procedure', 'expected' => $expect['procedure'], 'actual' => array_keys($procedures),
                    'pass' => array_key_exists($expect['procedure'], $procedures)];
            }
            foreach ($expect['tools'] as $tool) {
                $checks[] = ['check' => 'tool', 'expected' => $tool, 'actual' => array_keys($tools), 'pass' => isset($tools[$tool])];
            }
            // Siempre: ninguna respuesta con cifras sin respaldo (lo que revisa ReplyGuard antes de enviar).
            $checks[] = ['check' => 'numbers', 'expected' => true, 'actual' => $numbersOk, 'pass' => $numbersOk];
        }

        $verdicts = [];
        if ($error === null) {
            $judged = $this->judge->handle($workspace->id, $transcript, self::criteria($case));
            if ($judged === null) {
                $error = 'judge_unavailable';
            } else {
                $verdicts = $judged['verdicts'];
                $cost += $judged['cost'];
            }
        }
        $passed = $error === null && ! in_array(false, array_column($checks, 'pass'), true) && ! in_array(false, array_column($verdicts, 'pass'), true);

        return AgentTestResult::query()->create([
            'workspace_id' => $workspace->id, 'run_id' => $run->id, 'case_id' => $case->id, 'target' => $target,
            'status' => $error !== null ? 'error' : ($passed ? 'pass' : 'fail'),
            'transcript' => $transcript, 'verdicts' => $verdicts, 'checks' => $checks,
            'summary' => ['handoff' => $handoff, 'procedures' => array_map(fn ($k, $n) => ['key' => (string) $k, 'name' => $n], array_keys($procedures), array_values($procedures)),
                'tools' => array_map('strval', array_keys($tools)), 'turns' => count(array_filter($transcript, fn ($m) => $m['role'] === 'assistant'))],
            'error' => $error, 'cost_usd' => round($cost, 6),
        ]);
    }

    /** @return list<array{kind: string, text: string}> */
    public static function criteria(AgentTestCase $case): array
    {
        $out = [];
        foreach ((array) ($case->criteria ?? []) as $c) {
            if (is_array($c) && trim((string) ($c['text'] ?? '')) !== '') {
                $out[] = ['kind' => ($c['kind'] ?? 'must') === 'must_not' ? 'must_not' : 'must', 'text' => trim((string) $c['text'])];
            }
        }

        return $out;
    }
}
