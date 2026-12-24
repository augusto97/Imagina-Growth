<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentDraftPatch;
use App\Domain\Intelligence\Ai\Agent\Support\DraftConflict;
use App\Domain\Knowledge\Support\KnowledgeLimits;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Guarda la ficha del agente (0.5.0, `AgentSettings::profile`): «Lo que sabe» → Ficha y el paso «Tu agente aprende» del
 * asistente (0.15.0). Respeta el tope de palabras (`KnowledgeLimits::profileWords`) y deja la auditoría
 * `agent.profile_updated` (o `agent.profile_drafted`) solo con el conteo de palabras.
 *
 * Con `draft` (0.17.0, «Borrador y publicar»), la ficha queda en el borrador (`AgentConfig::storeDraft`) y el agente
 * sigue con la publicada hasta «Publicar»; sin él, se guarda en lo publicado como antes (`AgentConfig::prune`).
 *
 * Con `base` (0.77.0) llegan solo las partes que cambiaron y cómo estaban al abrir la pantalla: las demás quedan como estén
 * ahora y, si otra persona cambió la misma parte entre tanto, lanza `DraftConflict` sin guardar.
 */
final class SaveAgentProfile
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * @param  array<string, string|null>  $profile  las partes de la ficha (`PROFILE_KEYS`); con `merge`, solo las que
     *                                               vienen con texto cambian y las demás se conservan
     * @param  array{scope?: string|null, profile?: array<string, string|null>}|null  $base  cómo estaba lo que se cambió (`null`:
     *                                                                                       la ficha llega completa)
     *
     * @throws DraftConflict
     */
    public function handle(Workspace $workspace, array $profile, ?string $userId, bool $merge = false, ?string $scope = null, bool $scopeGiven = false, bool $draft = false, ?array $base = null): AgentSettings
    {
        return DB::transaction(fn (): AgentSettings => $this->save($workspace, $profile, $userId, $merge, $scope, $scopeGiven, $draft, $base));
    }

    /**
     * @param  array<string, string|null>  $profile
     * @param  array{scope?: string|null, profile?: array<string, string|null>}|null  $base
     */
    private function save(Workspace $workspace, array $profile, ?string $userId, bool $merge, ?string $scope, bool $scopeGiven, bool $draft, ?array $base): AgentSettings
    {
        $published = AgentSettings::query()->where('workspace_id', $workspace->id)->lockForUpdate()->first() ?? AgentSettings::current($workspace->id);
        $settings = $draft ? AgentConfig::overlay($published) : $published;
        $current = (array) ($settings->profile ?? $settings->policies ?? []);
        if ($base !== null) {
            $conflicts = AgentDraftPatch::conflicts(['base' => $base, 'profile' => $profile] + ($scopeGiven ? ['scope' => $scope] : []), ['scope' => $settings->scope, 'profile' => $current], ['profile']);
            if ($conflicts !== []) {
                throw new DraftConflict($conflicts);
            }
        }
        $next = [];
        foreach (AgentSettings::PROFILE_KEYS as $key) {
            $given = trim((string) ($profile[$key] ?? ''));
            $keep = ($merge && $given === '') || ($base !== null && ! array_key_exists($key, $profile));
            $next[$key] = $keep ? trim((string) ($current[$key] ?? '')) : $given;
        }
        $words = KnowledgeText::wordCount(implode("\n", $next));
        if ($words > KnowledgeLimits::profileWords()) {
            throw ValidationException::withMessages(['profile' => __('La ficha tiene :n palabras y el máximo es :max. Pasa lo largo a la biblioteca: el agente lo busca solo cuando hace falta.',
                ['n' => number_format($words, 0, ',', '.'), 'max' => number_format(KnowledgeLimits::profileWords(), 0, ',', '.')])]);
        }
        $before = $settings->profileWords();
        $profileBefore = $published->profileTexts();
        $settings->fill(['workspace_id' => $workspace->id, 'profile' => $next, 'updated_by' => $userId]);
        if ($scopeGiven) {
            $settings->scope = $scope;
        }
        if ($draft) {
            $published->fill(['workspace_id' => $workspace->id, 'updated_by' => $userId]);
            AgentConfig::storeDraft($published, $settings, $userId);
            $published->save();
        } elseif ($merge) {
            // Lo aprobado en el asistente se publica y pasa al borrador pendiente, para que «Publicar» no lo deshaga. Ahí la persona
            // corrige el texto del borrador (0.89.0), así que cada parte aprobada queda tal cual, sin sumarse a la de antes.
            AgentConfig::carryToDraft($settings, $profileBefore, $settings->instructionSections(),
                array_filter(array_map(fn (?string $text): string => trim((string) $text), array_intersect_key($profile, $next)), fn (string $text): bool => $text !== ''));
            $settings->save();
        } else {
            AgentConfig::prune($settings);
            $settings->save();
        }
        $this->audit->handle($draft ? 'agent.profile_drafted' : 'agent.profile_updated', null, ['before' => ['words' => $before], 'after' => ['words' => $words]], $workspace->id, null, $userId);

        return $settings;
    }
}
