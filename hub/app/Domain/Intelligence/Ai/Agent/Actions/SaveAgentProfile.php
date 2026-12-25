<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLimitReached;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLimits;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRoleTemplates;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Crea, cambia, borra, pausa, reanuda y ordena los agentes con una función (0.23.0, docs/diseno/varios-agentes.md §3.1 y
 * §3.7). Toda escritura de `ai_agents` pasa por aquí: la clave única, los topes del plan (`AgentLimits`), la limpieza de
 * lo que personaliza y la auditoría.
 *
 * Borrador y publicar: crear, cambiar y borrar quedan en el borrador (la fila; un agente nuevo no atiende hasta
 * «Publicar», uno publicado que se borra sigue atendiendo hasta entonces). Pausar, reanudar y el orden se aplican al
 * instante. Crear desde una plantilla suma sus reglas propuestas a «A quién va cada chat» (en el borrador); borrar quita
 * las reglas del agente del borrador.
 */
final class SaveAgentProfile
{
    /**
     * Claves que no puede tener un agente: el principal, lo que pide «Pruébalo» para que decidan las reglas y `order`
     * (la ruta `PUT agent/agents/order`).
     */
    public const RESERVED = [AgentProfile::MAIN, 'route', 'order'];

    public function __construct(private readonly RecordAuditLog $audit, private readonly SaveAgentRouting $routing) {}

    /** Desde una plantilla (`AgentRoleTemplates`), activo si cabe en el plan. */
    public function create(Workspace $workspace, string $template, ?string $name, ?string $userId, bool $withRules = true): AgentProfile
    {
        if (! in_array($template, AgentRoleTemplates::KEYS, true)) {
            throw ValidationException::withMessages(['template' => __('Esa plantilla no existe.')]);
        }
        $ctx = StrategyContext::for($workspace);
        $type = $ctx->businessType();
        $orders = ! $ctx->sellsByChat();
        if (($reason = AgentRoleTemplates::unavailable($template, $type, $orders)) !== null) {
            throw ValidationException::withMessages(['template' => __('agents.unavailable.'.$reason)]);
        }
        if (! AgentLimits::canActivate($workspace) || AgentLimits::rows($workspace->id) >= AgentLimits::ceiling()) {
            throw new AgentLimitReached(AgentLimits::max($workspace), AgentLimits::upgradePlan($workspace));
        }
        $fields = AgentRoleTemplates::fields($template, $type, $workspace->id, $orders);
        $name = mb_substr(trim((string) $name) !== '' ? trim((string) $name) : $fields['name'], 0, AgentProfile::NAME_MAX);
        $agent = new AgentProfile;
        $agent->forceFill([
            'workspace_id' => $workspace->id, 'key' => self::key($workspace->id, $name, $fields['role']), 'name' => $name, 'role' => $fields['role'],
            'avatar' => $fields['avatar'], 'description' => $fields['description'], 'instruction_sections' => $fields['instruction_sections'],
            'skills' => $fields['skills'], 'actions' => $fields['actions'], 'transfer' => $fields['transfer'], 'handoff_assignees' => [],
            'status' => 'active', 'position' => (int) AgentProfile::query()->where('workspace_id', $workspace->id)->max('position') + 1,
            'published' => null, 'pending_delete' => false, 'created_by' => $userId, 'updated_by' => $userId,
        ])->save();
        if ($withRules && ($rules = AgentRoleTemplates::rules($template, $agent->key, $type)) !== []) {
            $this->routing->store($workspace, [...SaveAgentRouting::draft($workspace->id), ...$rules], $userId);
        }
        $this->audit->handle('agent.profile_created', $agent, ['agent' => $agent->key, 'template' => $template], $workspace->id, null, $userId);

        return $agent;
    }

    /**
     * Cambia lo que dice el agente en el borrador: nombre, emoji, para qué sirve, lo que personaliza (`own`, parcial; null
     * vuelve a usar lo del principal), cómo pasa el chat y a quién asigna al pasarlo al equipo.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Workspace $workspace, AgentProfile $agent, array $data, ?string $userId): AgentProfile
    {
        $before = $agent->snapshot();
        if (array_key_exists('name', $data)) {
            $name = trim((string) $data['name']);
            if ($name === '') {
                throw ValidationException::withMessages(['name' => __('Este campo es obligatorio.')]);
            }
            $agent->name = mb_substr($name, 0, AgentProfile::NAME_MAX);
        }
        if (array_key_exists('avatar', $data)) {
            $agent->avatar = mb_substr(trim((string) $data['avatar']), 0, 16) ?: null;
        }
        if (array_key_exists('description', $data)) {
            $agent->description = mb_substr(trim((string) $data['description']), 0, AgentProfile::DESCRIPTION_MAX) ?: null;
        }
        if (is_array($data['own'] ?? null)) {
            foreach (self::own($workspace->id, $data['own']) as $field => $value) {
                $agent->setAttribute($field, $value);
            }
        }
        if (array_key_exists('transfer', $data)) {
            $agent->transfer = AgentProfile::normalizeTransfer($data['transfer']);
        }
        if (array_key_exists('handoff_assignees', $data)) {
            $agent->handoff_assignees = self::assignees($workspace->id, (array) $data['handoff_assignees']);
        }
        $agent->updated_by = $userId;
        $agent->save();
        if ($before !== $agent->snapshot()) {
            $this->audit->handle('agent.profile_drafted', $agent, ['agent' => $agent->key, 'before' => $before, 'after' => $agent->snapshot()], $workspace->id, null, $userId);
        }

        return $agent;
    }

    /** Borra en el borrador: uno publicado sigue atendiendo hasta «Publicar»; uno que nunca se publicó se borra del todo. */
    public function delete(Workspace $workspace, AgentProfile $agent, ?string $userId): void
    {
        $this->audit->handle('agent.profile_deleted', $agent, ['agent' => $agent->key, 'name' => $agent->name], $workspace->id, null, $userId);
        DB::transaction(function () use ($workspace, $agent, $userId): void {
            if (is_array($agent->published)) {
                $agent->forceFill(['pending_delete' => true, 'updated_by' => $userId])->save();
            } else {
                $agent->delete();
            }
            $rules = SaveAgentRouting::draft($workspace->id);
            $kept = array_values(array_filter($rules, fn (array $r) => $r['agent'] !== $agent->key));
            if ($kept !== $rules) {
                $this->routing->store($workspace, $kept, $userId);
            }
        });
    }

    /**
     * Devuelve al borrador un agente publicado que se iba a borrar al publicar (como «Restaurar» de los procedimientos).
     * Las reglas que se le quitaron al borrarlo no vuelven. Si ya no cabe activo en el plan, vuelve en pausa.
     */
    public function restore(Workspace $workspace, AgentProfile $agent, ?string $userId): AgentProfile
    {
        if (! $agent->pending_delete) {
            return $agent;
        }
        if (AgentLimits::rows($workspace->id) >= AgentLimits::ceiling()) {
            throw new AgentLimitReached(AgentLimits::max($workspace), AgentLimits::upgradePlan($workspace));
        }
        $status = $agent->status === 'active' && ! AgentLimits::canActivate($workspace) ? 'paused' : $agent->status;
        $agent->forceFill(['pending_delete' => false, 'status' => $status, 'updated_by' => $userId])->save();
        $this->audit->handle('agent.profile_restored', null, ['agent' => $agent->key], $workspace->id, null, $userId);

        return $agent;
    }

    /** Pausa o reanuda al instante (reanudar respeta el tope del plan). */
    public function setStatus(Workspace $workspace, AgentProfile $agent, string $status, ?string $userId): AgentProfile
    {
        if ($status === $agent->status) {
            return $agent;
        }
        if ($status === 'active' && ! AgentLimits::canActivate($workspace)) {
            throw new AgentLimitReached(AgentLimits::max($workspace), AgentLimits::upgradePlan($workspace));
        }
        $agent->forceFill(['status' => $status === 'active' ? 'active' : 'paused', 'updated_by' => $userId])->save();
        $this->audit->handle('agent.profile_status', null, ['agent' => $agent->key, 'status' => $agent->status], $workspace->id, null, $userId);

        return $agent;
    }

    /**
     * El orden de los agentes, al instante (las claves que no vienen quedan después, como estaban).
     *
     * @param  list<string>  $keys
     */
    public function order(Workspace $workspace, array $keys, ?string $userId): void
    {
        $agents = AgentProfile::query()->where('workspace_id', $workspace->id)->orderBy('position')->orderBy('created_at')->get()->keyBy('key');
        $ordered = [...array_values(array_unique(array_filter(array_map('strval', $keys), fn (string $k) => $agents->has($k)))), ...$agents->keys()->map(fn ($k) => (string) $k)->all()];
        $position = 0;
        foreach (array_values(array_unique($ordered)) as $key) {
            $agent = $agents->get($key);
            if ($agent !== null && $agent->position !== ++$position) {
                $agent->forceFill(['position' => $position])->save();
            }
        }
        $this->audit->handle('agent.profiles_ordered', null, ['keys' => array_values(array_unique($ordered))], $workspace->id, null, $userId);
    }

    /**
     * Lo que personaliza, limpio (solo las llaves que vienen; null o vacío = usa lo del principal).
     *
     * @param  array<string, mixed>  $own
     * @return array<string, mixed>
     */
    private static function own(string $workspaceId, array $own): array
    {
        $out = [];
        foreach (AgentProfile::OWN_FIELDS as $field) {
            if (! array_key_exists($field, $own)) {
                continue;
            }
            $value = $own[$field];
            $out[$field] = $value === null ? null : match ($field) {
                'persona_name' => mb_substr(trim((string) $value), 0, 40) ?: null,
                'scope' => mb_substr(trim((string) $value), 0, 500) ?: null,
                'personality' => is_array($value) ? (new AgentSettings)->forceFill(['personality' => $value])->personalityRules() : null,
                'instruction_sections' => is_array($value) ? AgentSettings::normalizeSections(array_map(fn ($s) => is_array($s) ? array_diff_key($s, ['shared' => true]) : $s, $value)) : null,
                'skills' => is_array($value) ? self::skills($workspaceId, $value) : null,
                'actions' => is_array($value) ? array_values(array_intersect(array_map('strval', $value),
                    AgentAction::query()->where('workspace_id', $workspaceId)->pluck('key')->map(fn ($k) => (string) $k)->all())) : null,
                'discount_rules' => is_array($value) ? ['enabled' => (bool) ($value['enabled'] ?? false), 'coupon_code' => self::stringOrNull($value['coupon_code'] ?? null, 40),
                    'min_subtotal' => is_numeric($value['min_subtotal'] ?? null) ? max(0, (float) $value['min_subtotal']) : null,
                    'description' => self::stringOrNull($value['description'] ?? null, 160)] : null,
                'follow_up' => is_array($value) ? (new AgentSettings)->forceFill(['follow_up' => $value])->followUpRules() : null,
                'max_steps' => is_numeric($value) ? max(2, min(10, (int) $value)) : null,
            };
        }
        // Un descuento encendido necesita su cupón y cómo ofrecerlo (como en el principal).
        if (is_array($out['discount_rules'] ?? null) && $out['discount_rules']['enabled'] && ($out['discount_rules']['coupon_code'] === null || $out['discount_rules']['description'] === null)) {
            throw ValidationException::withMessages(['own.discount_rules' => __('Escribe el código del cupón y cómo lo ofrece el agente.')]);
        }

        return $out;
    }

    /**
     * Las personas a las que asigna al pasar el chat al equipo: miembros que atienden la bandeja (ids públicos → internos).
     *
     * @param  array<int|string, mixed>  $publicIds
     * @return list<string>
     */
    private static function assignees(string $workspaceId, array $publicIds): array
    {
        $members = AssignConversation::agents($workspaceId);
        $out = [];
        foreach ($publicIds as $id) {
            $user = PrefixedId::decode(User::ID_PREFIX, is_string($id) ? $id : null);
            if ($user !== null && in_array($user, $members, true) && ! in_array($user, $out, true)) {
                $out[] = $user;
            }
        }

        return array_slice($out, 0, AgentProfile::ASSIGNEES_MAX);
    }

    /**
     * Todas las habilidades: las que vienen y, las que no, como las tiene el principal en el borrador (así el agente no
     * prende sin querer lo que el principal tiene apagado).
     *
     * @param  array<int|string, mixed>  $value
     * @return array<string, bool>
     */
    private static function skills(string $workspaceId, array $value): array
    {
        $out = AgentConfig::draft($workspaceId)->settings->skillRules();
        foreach (array_keys($out) as $skill) {
            if (array_key_exists($skill, $value)) {
                $out[$skill] = filter_var($value[$skill], FILTER_VALIDATE_BOOLEAN);
            }
        }

        return $out;
    }

    private static function stringOrNull(mixed $value, int $max): ?string
    {
        $text = mb_substr(trim((string) $value), 0, $max);

        return $text !== '' ? $text : null;
    }

    /** Una clave corta y única desde el nombre (`soporte`, `soporte_2`…), nunca `main` ni `route`. */
    private static function key(string $workspaceId, string $name, string $role): string
    {
        $base = mb_substr(trim((string) preg_replace('/_+/', '_', Str::slug(Str::ascii($name), '_')), '_'), 0, 28);
        if (preg_match(AgentProfile::KEY, $base) !== 1) {
            $base = $role;
        }
        $taken = array_map('strval', AgentProfile::query()->where('workspace_id', $workspaceId)->pluck('key')->all());
        $key = $base;
        for ($n = 2; in_array($key, $taken, true) || in_array($key, self::RESERVED, true); $n++) {
            $key = $base.'_'.$n;
        }

        return $key;
    }
}
