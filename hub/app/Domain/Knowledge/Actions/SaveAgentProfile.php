<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Knowledge\Support\KnowledgeLimits;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Validation\ValidationException;

/**
 * Guarda la ficha del agente (0.5.0, `AgentSettings::profile`): «Lo que sabe» → Ficha y el paso «Tu agente aprende» del
 * asistente (0.15.0). Respeta el tope de palabras (`KnowledgeLimits::profileWords`) y deja la auditoría
 * `agent.profile_updated` solo con el conteo de palabras.
 */
final class SaveAgentProfile
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * @param  array<string, string|null>  $profile  las partes de la ficha (`PROFILE_KEYS`); con `merge`, solo las que
     *                                               vienen con texto cambian y las demás se conservan
     */
    public function handle(Workspace $workspace, array $profile, ?string $userId, bool $merge = false, ?string $scope = null, bool $scopeGiven = false): AgentSettings
    {
        $settings = AgentSettings::current($workspace->id);
        $current = (array) ($settings->profile ?? $settings->policies ?? []);
        $next = [];
        foreach (AgentSettings::PROFILE_KEYS as $key) {
            $given = trim((string) ($profile[$key] ?? ''));
            $next[$key] = $merge && $given === '' ? trim((string) ($current[$key] ?? '')) : $given;
        }
        $words = KnowledgeText::wordCount(implode("\n", $next));
        if ($words > KnowledgeLimits::profileWords()) {
            throw ValidationException::withMessages(['profile' => __('La ficha tiene :n palabras y el máximo es :max. Pasa lo largo a la biblioteca: el agente lo busca solo cuando hace falta.',
                ['n' => number_format($words, 0, ',', '.'), 'max' => number_format(KnowledgeLimits::profileWords(), 0, ',', '.')])]);
        }
        $before = $settings->profileWords();
        $settings->fill(['workspace_id' => $workspace->id, 'profile' => $next, 'updated_by' => $userId]);
        if ($scopeGiven) {
            $settings->scope = $scope;
        }
        $settings->save();
        $this->audit->handle('agent.profile_updated', null, ['before' => ['words' => $before], 'after' => ['words' => $words]], $workspace->id, null, $userId);

        return $settings;
    }
}
