<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\FollowUp;

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentFollowUp;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Lo que ve la bandeja del seguimiento de un chat (0.73.0): cuál mensaje sigue, cuándo y por qué canal. Mira lo mismo que
 * el trabajo que lo manda (`FollowUpPlan`, `FollowUpRoute`), a la hora en que saldría:
 *
 * - `state = next`: sale solo a `at` por `channel` (si el horario legal o la frecuencia lo aplazan, `at` ya lo cuenta).
 * - `state = blocked`: tocaba, pero no hay por dónde (`reason`: sin permiso, pasadas las 24 horas, sin plantilla…) o está reclamando (0.91.0).
 * - `state = stopped`: se detuvo en este chat y se puede retomar (lo detuvo una persona o la IA vio que ya terminó).
 *
 * null: no hay nada que contar (apagado, sin IA, el chat espera nuestra respuesta, ya salieron todos, compró…).
 */
final class NextFollowUp
{
    /** @return array{state: 'next'|'blocked'|'stopped', step: int, total: int, at: string|null, channel: string|null, via: string|null, paid: bool, reason: string|null}|null */
    public static function for(Workspace $workspace, Conversation $c, ?CarbonInterface $now = null): ?array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $rules = AgentFollowUp::rules(AgentConfig::published($workspace->id), $c);
        $plan = FollowUpPlan::for($workspace, $c, $rules, $now);
        $out = ['step' => $plan->step, 'total' => $plan->total, 'at' => null, 'channel' => null, 'via' => null, 'paid' => false, 'reason' => null];
        if (in_array($plan->stopped, FollowUpPlan::RESUMABLE, true)) {
            return ['state' => 'stopped', 'reason' => $plan->stopped] + $out;
        }
        if ($plan->stopped === PolicyDecision::OPEN_CASE) {
            return ['state' => 'blocked', 'reason' => $plan->stopped] + $out; // está reclamando (0.91.0)
        }
        if ($plan->stopped !== null || $plan->at === null || $plan->contact === null || ! AgentFollowUp::hasAi($workspace)) {
            return null;
        }
        $at = FollowUpSchedule::daytime($plan->at->max($now), FollowUpPlan::timezone($workspace, $plan->contact));
        $route = FollowUpRoute::pick($workspace, $c, $plan->contact, $rules, $at);
        if ($route->via === null) {
            return ['state' => 'blocked', 'reason' => $route->reason] + $out;
        }

        return ['state' => 'next', 'at' => ($route->until ?? $at)->toIso8601String(), 'channel' => $route->account?->channel->value, 'via' => $route->via, 'paid' => $route->paid] + $out;
    }
}
