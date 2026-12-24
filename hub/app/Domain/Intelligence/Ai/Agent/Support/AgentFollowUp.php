<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpPlan;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpRoute;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpRules;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpSchedule;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * Seguimiento automático del agente (0.10.0; completo desde la 0.73.0, estudio → «Seguimiento», modulos.md M11): si el
 * cliente deja de responder, la IA retoma la conversación con varios mensajes en varios días, por el canal que se pueda.
 *
 * - `FollowUpRules`: los ajustes (del negocio o del agente que atiende el chat).
 * - `FollowUpPlan`: cuál mensaje toca, cuándo, y por qué se detuvo.
 * - `FollowUpRoute`: por dónde sale (el mismo chat, la plantilla de reactivación o el correo) según consentimiento y horario.
 * - `SalesAgent::followUp`: lo escribe. Si la conversación ya terminó, no envía nada y no vuelve a intentarlo.
 *
 * Aquí se buscan los chats (`due`, cada 15 minutos). Mirar un chat cuesta varias consultas, así que lo que se supo de él
 * queda en la caché con la hora desde la que vale la pena volver a mirarlo (`later`): un negocio con miles de chats
 * abiertos solo revisa los que cambiaron o ya les toca.
 */
final class AgentFollowUp
{
    /** Chats que se mandan por vuelta en un espacio de trabajo. */
    public const PER_RUN = 100;

    /** Chats que se miran por vuelta (los más antiguos primero). */
    public const SCAN = 5000;

    /** Cuándo volver a mirar un chat que hoy no necesita seguimiento. */
    private const RECHECK_HOURS = 6;

    /** ¿Alguien en este espacio de trabajo usa el seguimiento? (los ajustes del negocio o los de un agente) */
    public static function enabled(AgentConfigView $view): bool
    {
        if (! $view->settings->enabled) {
            return false;
        }
        foreach (self::ruleSets($view) as $rules) {
            if (self::runs($view->settings, $rules)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Los ajustes que valen en este chat: los del agente que lo atiende si tiene los suyos; si no, los del negocio.
     *
     * @return array{enabled: bool, steps: list<int>, team: bool, best_hour: bool, ask_permission: bool, other_channels: bool, paid_templates: bool}
     */
    public static function rules(AgentConfigView $view, Conversation $c): array
    {
        $rules = $view->settings->followUpRules();
        foreach ($c->ai_agent_id !== null ? $view->activeAgents() : [] as $agent) {
            if ($agent->id === $c->ai_agent_id && is_array($agent->getAttribute('follow_up'))) {
                $rules = FollowUpRules::from($agent->getAttribute('follow_up'));
            }
        }
        $rules['enabled'] = $rules['enabled'] && self::runs($view->settings, $rules);

        return $rules;
    }

    /** @return list<Conversation> los chats a los que les toca un mensaje ahora */
    public static function due(Workspace $workspace, AgentConfigView $view, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $waits = [];
        foreach (self::enabled($view) ? self::ruleSets($view) : [] as $rules) {
            $waits = $rules['enabled'] ? [...$waits, ...$rules['steps']] : $waits;
        }
        if ($waits === [] || ! self::hasAi($workspace)) {
            return [];
        }
        // «Al día siguiente» se puede adelantar para caber en las 24 horas; con la mejor hora se corre hasta un día.
        $from = min(array_map(fn (int $h) => $h >= 20 && $h <= 24 ? FollowUpSchedule::MIN_GAP : max(1, $h - 3), $waits));
        $to = max($waits) + 24 + (max($waits) >= 20 ? FollowUpSchedule::GRACE_DAYS : FollowUpSchedule::GRACE);
        $rows = OpenPromises::without(Conversation::query(), $workspace->id)->where('status', 'open')->whereNull('ai_review_turn_id')
            ->whereBetween('last_outbound_at', [$now->subHours($to), $now->subHours($from)])
            ->where(fn ($q) => $q->whereNull('last_inbound_at')->orWhereColumn('last_inbound_at', '<=', 'last_outbound_at'))
            ->where(fn ($q) => $q->whereNull('ai_hold')->orWhereNotIn('ai_hold', ['person', 'task'])->orWhere('ai_mode', 'auto'))
            ->whereNotIn('contact_id', ContactRelationship::idsWithout('ai'))
            ->orderBy('last_outbound_at')->limit(self::SCAN)->get();

        $due = [];
        foreach ($rows->chunk(500) as $chunk) {
            $keys = [];
            foreach ($chunk as $c) {
                $keys[$c->id] = self::key($c, self::rules($view, $c));
            }
            /** @var array<string, mixed> $known */
            $known = Cache::many(array_values($keys));
            foreach ($chunk as $c) {
                if (is_numeric($known[$keys[$c->id]] ?? null) && (int) $known[$keys[$c->id]] > $now->getTimestamp()) {
                    continue;
                }
                $rules = self::rules($view, $c);
                $plan = FollowUpPlan::for($workspace, $c, $rules, $now);
                if ($plan->due($now)) {
                    // Mientras el trabajo espera en la cola, otra vuelta no lo encola de nuevo.
                    self::later($c, $rules, $now->addHours(2), $now);
                    $due[] = $c;
                } else {
                    self::later($c, $rules, $plan->at ?? $now->addHours(self::RECHECK_HOURS), $now);
                }
                if (count($due) >= self::PER_RUN) {
                    return $due;
                }
            }
        }

        return $due;
    }

    /**
     * ¿Le queda un seguimiento a este chat? (el cierre por inactividad lo espera). Falso si ya no toca, si no hay por
     * dónde escribirle o si la IA no está disponible.
     */
    public static function pending(Workspace $workspace, AgentConfigView $view, Conversation $c, ?CarbonInterface $now = null): bool
    {
        $now = CarbonImmutable::instance($now ?? now());
        $rules = self::rules($view, $c);
        $plan = FollowUpPlan::for($workspace, $c, $rules, $now);
        if ($plan->stopped !== null || $plan->at === null || $plan->contact === null || ! self::hasAi($workspace)) {
            return false;
        }

        return FollowUpRoute::pick($workspace, $c, $plan->contact, $rules, $plan->at->max($now))->via !== null;
    }

    /** ¿Hay con qué escribirlos? Sin clave, sin IA en el plan o con el gasto del mes agotado no se intenta ninguno. */
    public static function hasAi(Workspace $workspace): bool
    {
        return app(AiGateway::class)->available($workspace->id);
    }

    /**
     * No volver a mirar este chat antes de `$until` (mientras no le escribamos otra vez ni cambien los ajustes).
     *
     * @param  array<string, mixed>  $rules
     */
    public static function later(Conversation $c, array $rules, CarbonImmutable $until, ?CarbonInterface $now = null): void
    {
        $seconds = (int) CarbonImmutable::instance($now ?? now())->diffInSeconds($until, false);
        if ($seconds > 0) {
            Cache::put(self::key($c, $rules), $until->getTimestamp(), $seconds);
        }
    }

    /** @param  array<string, mixed>  $rules */
    public static function forget(Conversation $c, array $rules): void
    {
        Cache::forget(self::key($c, $rules));
    }

    /** @param  array<string, mixed>  $rules */
    private static function key(Conversation $c, array $rules): string
    {
        return 'ws:'.$c->workspace_id.':agent-follow-up:'.$c->id.':'.($c->last_outbound_at?->getTimestamp() ?? 0).':'.substr(md5((string) json_encode($rules)), 0, 8);
    }

    /**
     * Con el agente apagado para todos los chats (`default_mode = off`) solo hay seguimiento de lo que atiende el equipo.
     *
     * @param  array{enabled: bool, team: bool}  $rules
     */
    private static function runs(AgentSettings $settings, array $rules): bool
    {
        return $settings->enabled && $rules['enabled'] && ($settings->default_mode !== 'off' || $rules['team']);
    }

    /** @return list<array{enabled: bool, steps: list<int>, team: bool, best_hour: bool, ask_permission: bool, other_channels: bool, paid_templates: bool}> */
    private static function ruleSets(AgentConfigView $view): array
    {
        $own = array_filter(array_map(fn (AgentProfile $a) => $a->getAttribute('follow_up'), $view->activeAgents()), 'is_array');

        return [$view->settings->followUpRules(), ...array_values(array_map(fn (array $f) => FollowUpRules::from($f), $own))];
    }
}
