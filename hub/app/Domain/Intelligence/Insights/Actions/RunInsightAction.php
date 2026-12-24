<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Actions;

use App\Domain\Campaigns\Actions\CreateCalendarCampaign;
use App\Domain\Campaigns\Audience\AudienceQuery;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Intelligence\Insights\Support\CampaignChannel;
use App\Domain\Intelligence\Insights\Support\InsightAudience;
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
 * que creó o prendió): con eso `ActionedSales` dice cuánto vendió cada recomendación atendida (0.33.0, R11). Lo que no
 * quedó funcionando (`PENDING`) no la cierra: lleva a terminarlo y la recomendación sigue abierta con `started`, hasta
 * que se prenda (`OpenInsights`, 0.84.0).
 */
final class RunInsightAction
{
    /**
     * Todavía no quedó hecho: a la estrategia le falta un paso (conectar algo, el plan), la automatización quedó en
     * borrador con algo pendiente (`flow_draft`) o ya existía apagada, en pausa o en borrador (`flow_off`), o no hay un
     * canal por donde enviar la campaña (`channel_missing`). La SPA repite la lista en `features/insights/api.ts`.
     */
    public const PENDING = ['strategy_needs_setup', 'flow_draft', 'flow_off', 'channel_missing'];

    public function __construct(
        private readonly CreateFlowFromLibrary $flows,
        private readonly RecordAuditLog $audit,
        private readonly CreateCalendarCampaign $calendar,
        private readonly ActivateStrategy $strategies,
        private readonly SaveSegment $segments,
    ) {}

    /**
     * @param  int|null  $discount  el porcentaje del cupón que da lo que se prende; 0, ninguno; null, el recomendado (0.84.0)
     * @return array{to: string, result: string}
     *
     * @throws InvalidFlow si sin el descuento no queda ningún mensaje
     */
    public function handle(Insight $insight, User $user, ?int $discount = null): array
    {
        $action = (array) ($insight->recommended_action ?? []);
        $payload = (array) ($action['payload'] ?? []);
        $kind = (string) ($action['kind'] ?? 'link');
        $workspaceId = (string) $insight->workspace_id;
        [$to, $result, $refs] = match ($kind) {
            'activate_flow' => $this->activateFlow((string) ($payload['library_key'] ?? ''), $user, $insight, $discount),
            'create_campaign' => $this->createCampaign($payload, $user, $workspaceId),
            'calendar_campaign' => $this->calendarCampaign($payload, $user, $workspaceId),
            'activate_strategy' => $this->activateStrategy((string) ($payload['strategy_key'] ?? ''), $user, $workspaceId, $discount),
            'create_segment' => $this->createSegment($payload, $user),
            'limit_frequency' => $this->limitFrequency($payload, $user, $workspaceId),
            default => [(string) ($action['to'] ?? 'hallazgos'), 'link', []],
        };
        if (in_array($result, self::PENDING, true)) {
            $action['started'] = now()->toIso8601String();
            $insight->forceFill(['recommended_action' => $action])->save();

            return ['to' => $to, 'result' => $result];
        }
        $this->complete($insight, $result, $refs);

        return ['to' => $to, 'result' => $result];
    }

    /**
     * La recomendación quedó atendida, con lo que dejó (también desde «Para hoy», que aprueba la campaña sin pasar por el editor; 0.89.0).
     *
     * @param  array<string, list<string>>  $refs  las campañas, automatizaciones, grupos o estrategia que creó o prendió
     */
    public function complete(Insight $insight, string $result, array $refs): void
    {
        $action = (array) ($insight->recommended_action ?? []);
        unset($action['started']);
        $action['done'] = ['result' => $result, 'at' => now()->toIso8601String(), 'refs' => $refs];
        $insight->forceFill(['status' => 'actioned', 'dismissed_at' => now(), 'recommended_action' => $action])->save();
        $this->audit->handle('insight.actioned', $insight, ['detector' => $insight->detector_key, 'action' => (string) ($action['kind'] ?? 'link'), 'result' => $result], (string) $insight->workspace_id);
    }

    /**
     * Un flujo que ya estaba activo antes de la recomendación no cuenta como lo que hizo (sus ventas no son de ella).
     * Uno que existe apagado no se prende desde aquí: su pantalla pregunta qué hacer con quienes quedaron a medias.
     *
     * @return array{0: string, 1: string, 2: array<string, list<string>>}
     */
    private function activateFlow(string $key, User $user, Insight $insight, ?int $discount): array
    {
        $existing = Flow::query()->where('template_key', $key)->where('status', '!=', Flow::ARCHIVED)
            ->orderByRaw("status = 'active' DESC, waiting_since IS NOT NULL DESC")->first();
        if ($existing !== null) {
            $refs = ['flows' => [(string) $existing->id]];
            $after = $existing->activated_at !== null && $insight->created_at !== null && $existing->activated_at->greaterThanOrEqualTo($insight->created_at);
            [$result, $refs] = match (true) {
                $existing->status === Flow::ACTIVE => ['already_active', $after ? $refs : []],
                $existing->status === Flow::DRAFT && $existing->waiting_since !== null => ['flow_waiting', $refs],
                default => ['flow_off', $refs],
            };

            return ['flujos/'.$existing->publicId(), $result, $refs];
        }
        $created = $this->flows->handle($key, true, $user->id, null, $discount);
        $result = $created['activated'] ? 'flow_activated' : ($created['waiting'] ? 'flow_waiting' : 'flow_draft');

        return ['flujos/'.$created['flow']->publicId(), $result, ['flows' => [(string) $created['flow']->id]]];
    }

    /**
     * Prende la estrategia con los valores recomendados (ActivateStrategy). Si le falta un paso o el plan no la
     * incluye, lleva a la estrategia sin marcar la recomendación.
     *
     * @return array{0: string, 1: string, 2: array<string, list<string>>}
     */
    private function activateStrategy(string $key, User $user, string $workspaceId, ?int $discount): array
    {
        if (StrategyRegistry::find($key) === null) {
            throw ValidationException::withMessages(['action' => __('No encontramos la estrategia de esta acción.')]);
        }
        $workspace = Workspace::query()->findOrFail($workspaceId);
        try {
            $result = $this->strategies->handle($workspace, $key, $discount === null ? [] : ['discount' => $discount], $user->id);
        } catch (StrategyNotReady|PlanRequired $e) {
            if ($e instanceof StrategyNotReady && isset($e->issues['discount'])) {
                throw new InvalidFlow(['discount' => $e->issues['discount']]);
            }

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
     * La campaña con el grupo ya elegido, por un canal que el negocio tiene (`CampaignChannel`); sin ninguno, a conectarlo.
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: string, 1: string, 2: array<string, list<string>>}
     */
    private function createCampaign(array $payload, User $user, string $workspaceId): array
    {
        $segments = InsightAudience::segments((string) ($payload['system_key'] ?? ''));
        if ($segments === []) {
            throw ValidationException::withMessages(['action' => __('No encontramos el grupo de clientes de esta acción.')]);
        }
        $channel = CampaignChannel::for($workspaceId);
        if ($channel === null) {
            return [CampaignChannel::connect()['to'], 'channel_missing', []];
        }
        $campaign = Campaign::query()->create([
            'workspace_id' => $workspaceId,
            'name' => mb_substr((string) ($payload['name'] ?? $segments[0]->name), 0, 160),
            'channel' => $channel,
            'audience' => AudienceQuery::normalize(['segments_include' => array_map(fn (Segment $s) => $s->publicId(), $segments)]),
            'created_by' => $user->id,
        ]);
        $this->audit->handle('campaign.created', $campaign, ['name' => $campaign->name, 'channel' => $campaign->channel, 'source' => 'insight'], $workspaceId);

        return ['campanas/'.$campaign->publicId().'/editar?paso=audience', 'campaign_created', ['campaigns' => [(string) $campaign->id]]];
    }
}
