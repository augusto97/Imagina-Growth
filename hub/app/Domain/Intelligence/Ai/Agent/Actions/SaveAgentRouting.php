<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRouting;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Validation\ValidationException;

/**
 * Guarda «A quién va cada chat» (0.23.0, docs/diseno/varios-agentes.md §3.3, `PUT agent/routing`) en el borrador:
 * `routing` es un campo más de `AgentConfig::DRAFT_FIELDS` y los chats siguen con las reglas publicadas hasta «Publicar».
 * Limpia con `AgentRouting::normalize`, exige que cada regla vaya al principal o a un agente del borrador y deja solo las
 * cuentas de este espacio de trabajo.
 */
final class SaveAgentRouting
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * @param  list<mixed>  $rules
     * @return list<array{agent: string, conditions: array<string, mixed>}>
     */
    public function handle(Workspace $workspace, array $rules, ?string $userId): array
    {
        $routing = AgentRouting::normalize($rules);
        $keys = [AgentProfile::MAIN, ...array_map(fn (AgentProfile $a) => $a->key, AgentProfile::draftFor($workspace->id))];
        foreach ($routing as $i => $rule) {
            if (! in_array($rule['agent'], $keys, true)) {
                throw ValidationException::withMessages(["rules.{$i}.agent" => __('Ese agente no existe.')]);
            }
        }
        $routing = self::ownAccounts($workspace->id, $routing);

        return $this->store($workspace, $routing, $userId);
    }

    /**
     * Las reglas del borrador como están ahora (lo que ve el estudio).
     *
     * @return list<array{agent: string, conditions: array<string, mixed>}>
     */
    public static function draft(string $workspaceId): array
    {
        return AgentRouting::normalize(AgentConfig::draft($workspaceId)->settings->getAttribute('routing'));
    }

    /**
     * Escribe las reglas en el borrador (sin validar contra los agentes: lo usan crear y borrar un agente).
     *
     * @param  list<array{agent: string, conditions: array<string, mixed>}>  $routing
     * @return list<array{agent: string, conditions: array<string, mixed>}>
     */
    public function store(Workspace $workspace, array $routing, ?string $userId): array
    {
        $published = AgentSettings::current($workspace->id);
        $edited = AgentConfig::overlay($published);
        $before = AgentRouting::normalize($edited->getAttribute('routing'));
        $edited->setAttribute('routing', $routing !== [] ? $routing : null);
        AgentConfig::storeDraft($published, $edited, $userId);
        $published->save();
        if ($before !== $routing) {
            $this->audit->handle('agent.routing_drafted', null, ['before' => $before, 'after' => $routing], $workspace->id, null, $userId);
        }

        return $routing;
    }

    /**
     * Quita de las reglas las cuentas que no son de este espacio de trabajo (una regla que se queda sin cuentas ya no
     * filtra por cuenta).
     *
     * @param  list<array{agent: string, conditions: array<string, mixed>}>  $routing
     * @return list<array{agent: string, conditions: array<string, mixed>}>
     */
    private static function ownAccounts(string $workspaceId, array $routing): array
    {
        $wanted = [];
        foreach ($routing as $rule) {
            foreach ((array) ($rule['conditions']['accounts'] ?? []) as $account) {
                $id = PrefixedId::decode(ChannelAccount::ID_PREFIX, (string) $account);
                if ($id !== null) {
                    $wanted[(string) $account] = $id;
                }
            }
        }
        if ($wanted === []) {
            return $routing;
        }
        $own = array_flip(array_map('strval', ChannelAccount::query()->where('workspace_id', $workspaceId)->whereIn('id', array_values($wanted))->pluck('id')->all()));
        foreach ($routing as $i => $rule) {
            $routing[$i]['conditions']['accounts'] = array_values(array_filter((array) ($rule['conditions']['accounts'] ?? []),
                fn ($a) => isset($wanted[(string) $a], $own[$wanted[(string) $a]])));
        }

        return $routing;
    }
}
