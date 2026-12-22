<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Actions;

use App\Domain\Campaigns\Actions\CreateCalendarCampaign;
use App\Domain\Campaigns\Audience\AudienceQuery;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Segments\Actions\SaveSegment;
use App\Domain\Segments\Models\Segment;
use App\Domain\Strategies\Actions\ActivateStrategy;
use App\Domain\Strategies\Models\WorkspaceStrategy;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Strategies\Support\PlanRequired;
use App\Domain\Strategies\Support\StrategyNotReady;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Validation\ValidationException;

/**
 * «Hacer ahora» con 1 clic (inteligencia.md §5): activa el flujo de la biblioteca, prende la estrategia, crea la
 * campaña con el segmento ya elegido o el grupo con sus condiciones, o baja el límite de mensajes por semana; marca el
 * hallazgo como atendido y devuelve a dónde llevar a la persona. Los enlaces simples solo marcan.
 *
 * Lo que dejó la acción queda en `recommended_action.done` (`result`, `at` y `refs` con los flujos, campañas o grupos
 * que creó o prendió): con eso `ActionedSales` dice cuánto vendió cada recomendación atendida (0.33.0, R11). Una
 * estrategia a la que le falta un paso (conectar algo, el plan) no marca nada: lleva a la estrategia para terminarlo.
 */
final class RunInsightAction
{
    public function __construct(
        private readonly CreateFlowFromLibrary $flows,
        private readonly RecordAuditLog $audit,
        private readonly CreateCalendarCampaign $calendar,
        private readonly ActivateStrategy $strategies,
        private readonly SaveSegment $segments,
    ) {}

    /** @return array{to: string, result: string} */
    public function handle(Insight $insight, User $user): array
    {
        $action = (array) ($insight->recommended_action ?? []);
        $payload = (array) ($action['payload'] ?? []);
        $kind = (string) ($action['kind'] ?? 'link');
        $workspaceId = (string) $insight->workspace_id;
        [$to, $result, $refs] = match ($kind) {
            'activate_flow' => $this->activateFlow((string) ($payload['library_key'] ?? ''), $user),
            'create_campaign' => $this->createCampaign($payload, $user, $workspaceId),
            'calendar_campaign' => $this->calendarCampaign($payload, $user, $workspaceId),
            'activate_strategy' => $this->activateStrategy((string) ($payload['strategy_key'] ?? ''), $user, $workspaceId),
            'create_segment' => $this->createSegment($payload, $user),
            'limit_frequency' => $this->limitFrequency($payload, $user, $workspaceId),
            default => [(string) ($action['to'] ?? 'hallazgos'), 'link', []],
        };
        if ($result === 'strategy_needs_setup') {
            return ['to' => $to, 'result' => $result];
        }
        $action['done'] = ['result' => $result, 'at' => now()->toIso8601String(), 'refs' => $refs];
        $insight->forceFill(['status' => 'actioned', 'dismissed_at' => now(), 'recommended_action' => $action])->save();
        $this->audit->handle('insight.actioned', $insight, ['detector' => $insight->detector_key, 'action' => $kind, 'result' => $result], $workspaceId);

        return ['to' => $to, 'result' => $result];
    }

    /**
     * Un flujo que ya estaba activo no cuenta como lo que hizo la recomendación (sus ventas no son de ella).
     *
     * @return array{0: string, 1: string, 2: array<string, list<string>>}
     */
    private function activateFlow(string $key, User $user): array
    {
        $existing = Flow::query()->where('template_key', $key)->where('status', '!=', Flow::ARCHIVED)->orderByRaw("status = 'active' DESC")->first();
        if ($existing !== null) {
            $active = $existing->status === Flow::ACTIVE;

            return ['flujos/'.$existing->publicId(), $active ? 'already_active' : 'exists', $active ? [] : ['flows' => [(string) $existing->id]]];
        }
        $created = $this->flows->handle($key, true, $user->id);

        return ['flujos/'.$created['flow']->publicId(), $created['activated'] ? 'flow_activated' : 'flow_draft', ['flows' => [(string) $created['flow']->id]]];
    }

    /**
     * Prende la estrategia con los valores recomendados (ActivateStrategy). Si le falta un paso o el plan no la
     * incluye, lleva a la estrategia sin marcar la recomendación.
     *
     * @return array{0: string, 1: string, 2: array<string, list<string>>}
     */
    private function activateStrategy(string $key, User $user, string $workspaceId): array
    {
        if (StrategyRegistry::find($key) === null) {
            throw ValidationException::withMessages(['action' => __('No encontramos la estrategia de esta acción.')]);
        }
        $workspace = Workspace::query()->findOrFail($workspaceId);
        try {
            $result = $this->strategies->handle($workspace, $key, [], $user->id);
        } catch (StrategyNotReady|PlanRequired) {
            return ['estrategias/'.$key, 'strategy_needs_setup', []];
        }
        if (! $result['activated']) {
            return ['estrategias/'.$key, 'strategy_already_on', []];
        }
        $refs = (array) (WorkspaceStrategy::query()->where('strategy_key', $key)->first()->refs ?? []);

        return ['estrategias/'.$key, 'strategy_activated', ['strategy' => [$key], 'flows' => array_values(array_map('strval', (array) ($refs['flows'] ?? [])))]];
    }

    /**
     * El grupo con las condiciones del hallazgo (SaveSegment lo valida y lo calcula).
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: string, 1: string, 2: array<string, list<string>>}
     */
    private function createSegment(array $payload, User $user): array
    {
        $definition = $payload['definition'] ?? null;
        if (! is_array($definition)) {
            throw ValidationException::withMessages(['action' => __('No encontramos las condiciones del grupo de esta acción.')]);
        }
        $segment = $this->segments->handle(null, ['name' => mb_substr((string) ($payload['name'] ?? __('Grupo de una recomendación')), 0, 120), 'description' => __('Lo creaste desde una recomendación.'), 'definition' => $definition], $user);

        return ['segmentos/'.$segment->publicId(), 'segment_created', ['segments' => [(string) $segment->id]]];
    }

    /**
     * Baja el límite de mensajes de promoción por semana de cada persona (SendPolicy). Nunca lo sube.
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: string, 1: string, 2: array<string, list<string>>}
     */
    private function limitFrequency(array $payload, User $user, string $workspaceId): array
    {
        $workspace = Workspace::query()->findOrFail($workspaceId);
        $perWeek = max(1, min(14, (int) ($payload['marketing_per_week'] ?? 3)));
        $settings = (array) ($workspace->settings ?? []);
        $frequency = (array) ($settings['frequency'] ?? []);
        $before = (int) ($frequency['marketing_per_week'] ?? 3);
        if ($before <= $perWeek) {
            return ['campanas', 'frequency_already', []];
        }
        $frequency['marketing_per_week'] = $perWeek;
        $settings['frequency'] = $frequency;
        $workspace->forceFill(['settings' => $settings])->save();
        $this->audit->handle('workspace.frequency_limited', $workspace, ['before' => $before, 'after' => $perWeek, 'source' => 'insight'], $workspaceId, null, $user->id);

        return ['campanas', 'frequency_limited', []];
    }

    /**
     * La campaña de un momento del calendario comercial, lista en borrador (idempotente).
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: string, 1: string, 2: array<string, list<string>>}
     */
    private function calendarCampaign(array $payload, User $user, string $workspaceId): array
    {
        $workspace = Workspace::query()->findOrFail($workspaceId);
        $result = $this->calendar->handle($workspace, (string) ($payload['moment'] ?? ''), is_numeric($payload['year'] ?? null) ? (int) $payload['year'] : null, $user->id);

        return ['campanas/'.$result['campaign']->publicId().'/editar?paso=audience', $result['created'] ? 'campaign_created' : 'campaign_exists', ['campaigns' => [(string) $result['campaign']->id]]];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: string, 1: string, 2: array<string, list<string>>}
     */
    private function createCampaign(array $payload, User $user, string $workspaceId): array
    {
        $segment = Segment::query()->where('system_key', (string) ($payload['system_key'] ?? ''))->first();
        if ($segment === null) {
            throw ValidationException::withMessages(['action' => __('No encontramos el grupo de clientes de esta acción.')]);
        }
        $channel = in_array($payload['channel'] ?? null, Campaign::CHANNELS, true) ? (string) $payload['channel'] : 'email';
        $campaign = Campaign::query()->create([
            'workspace_id' => $workspaceId,
            'name' => mb_substr((string) ($payload['name'] ?? $segment->name), 0, 160),
            'channel' => $channel,
            'audience' => AudienceQuery::normalize(['segments_include' => [$segment->publicId()]]),
            'created_by' => $user->id,
        ]);
        $this->audit->handle('campaign.created', $campaign, ['name' => $campaign->name, 'channel' => $campaign->channel, 'source' => 'insight'], $workspaceId);

        return ['campanas/'.$campaign->publicId().'/editar?paso=audience', 'campaign_created', ['campaigns' => [(string) $campaign->id]]];
    }
}
