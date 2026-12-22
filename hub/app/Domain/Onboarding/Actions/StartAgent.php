<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Actions;

use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpRules;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;

/**
 * «Elige cómo atiende» (0.15.0, último paso de «Pruébalo»): el agente queda prendido en automático y responde siempre,
 * si nadie del equipo responde a tiempo o solo fuera del horario (`AgentSettings::WHEN`). Lo demás de «Cuándo atiende»
 * (espera, a quién) queda como estaba. Auditoría `agent.started`.
 */
final class StartAgent
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /** @param  bool|null  $followUp  «Retomar a quien deja de responder» (0.73.0): null no toca lo que haya */
    public function handle(Workspace $workspace, string $when, ?string $userId, ?bool $followUp = null): AgentSettings
    {
        $settings = AgentSettings::current($workspace->id);
        $before = ['enabled' => (bool) $settings->enabled, 'mode' => $settings->default_mode, 'when' => $settings->attentionRules()['when']];
        $attention = array_replace($settings->attentionRules(), ['when' => in_array($when, AgentSettings::WHEN, true) ? $when : 'always']);
        $settings->fill([
            'workspace_id' => $workspace->id, 'enabled' => true, 'default_mode' => 'auto',
            'attention' => (new AgentSettings(['attention' => $attention]))->attentionRules(), 'updated_by' => $userId,
        ]);
        if ($followUp !== null && $settings->followUpRules()['enabled'] !== $followUp) {
            $settings->follow_up = FollowUpRules::merge(['enabled' => $followUp], $settings->follow_up);
        }
        AgentConfig::prune($settings); // «Cómo atiende» también va al borrador (0.17.0): lo que se elige aquí queda publicado
        $settings->save();
        $this->audit->handle('agent.started', null, ['before' => $before, 'after' => ['enabled' => true, 'mode' => 'auto', 'when' => $attention['when']] + ($followUp !== null ? ['follow_up' => $followUp] : [])], $workspace->id, null, $userId);

        return $settings;
    }
}
