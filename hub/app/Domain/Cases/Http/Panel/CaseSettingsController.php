<?php

declare(strict_types=1);

namespace App\Domain\Cases\Http\Panel;

use App\Domain\Cases\Support\CaseDeadline;
use App\Domain\Cases\Support\CaseMenu;
use App\Domain\Cases\Support\CaseSettings;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Los ajustes de los casos (0.91.0, docs/diseno/casos-pqr-ayuda.md §2): qué se recibe y en cuántos días hábiles, a quién le llega, los pasos de una
 * devolución o una garantía, sin promociones mientras haya un reclamo y si «Casos» sale en el menú antes del primero. El formulario público y la
 * plantilla de WhatsApp los guarda `CaseFormSettingsController`.
 */
final class CaseSettingsController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** GET cases/settings */
    public function show(): JsonResponse
    {
        Gate::authorize('ws.manageInbox');

        return response()->json(self::present($this->current->get()));
    }

    /** PATCH cases/settings {kinds?: {tipo: {on?, days?}}, owner?: usr_|null, team?: itm_|null, steps?: {return?, warranty?}, quiet?, menu?}: solo lo que cambia */
    public function update(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate(Arr::except(CaseSettings::rules(), 'template'));
        $workspace = $this->current->get();
        $fields = array_keys($data);
        $kinds = array_map(fn (array $rule): bool => $rule['on'], CaseSettings::for($workspace)['kinds']);
        foreach ((array) ($data['kinds'] ?? []) as $kind => $rule) {
            $kinds[$kind] = (bool) ($rule['on'] ?? $kinds[$kind]);
        }
        if (! in_array(true, $kinds, true)) {
            throw ValidationException::withMessages(['kinds' => __('Deja al menos un tipo prendido: sin ninguno, no se puede abrir un caso.')]);
        }
        if (isset($data['owner'])) {
            $owner = PrefixedId::decode(User::ID_PREFIX, (string) $data['owner']);
            if ($owner === null || ! in_array($owner, AssignConversation::agents($workspace->id), true)) {
                throw ValidationException::withMessages(['owner' => __('Elige a alguien del equipo que atienda conversaciones.')]);
            }
            $data['owner'] = $owner;
        }
        if (isset($data['team'])) {
            $team = PrefixedId::decode(InboxTeam::ID_PREFIX, (string) $data['team']);
            if ($team === null || ! InboxTeam::query()->whereKey($team)->exists()) {
                throw ValidationException::withMessages(['team' => __('Ese equipo ya no existe. Elige otro.')]);
            }
            $data['team'] = $team;
        }
        CaseSettings::save($workspace, $data);
        $this->audit->handle('support_case.settings_updated', null, array_intersect_key($data, ['quiet' => 1, 'menu' => 1]) + ['fields' => $fields], $workspace->id);

        return response()->json(self::present($workspace));
    }

    /** @return array<string, mixed> */
    private static function present(Workspace $workspace): array
    {
        $settings = CaseSettings::for($workspace);
        $country = strtoupper((string) $workspace->country) ?: 'CO';
        [$owner, $team] = [$settings['owner'], $settings['team'] !== null ? InboxTeam::query()->find($settings['team']) : null];

        return [
            'settings' => array_replace(Arr::except($settings, 'template'), [
                // Quien ya no atiende sigue a la vista, para cambiarlo.
                'owner' => $owner !== null ? ['id' => PrefixedId::encode(User::ID_PREFIX, $owner), 'name' => (string) User::query()->whereKey($owner)->value('name'), 'here' => in_array($owner, AssignConversation::agents($workspace->id), true)] : null,
                'team' => $team !== null ? ['id' => $team->publicId(), 'name' => $team->name] : null,
            ]),
            'country' => $country, 'legal' => CaseDeadline::LEGAL[$country] ?? null,
            'limits' => ['days' => CaseSettings::MAX_DAYS, 'steps' => CaseSettings::MAX_STEPS, 'step' => CaseSettings::MAX_STEP],
            // Con el primer caso, con la página prendida o si el agente los abre, «Casos» sale en el menú sin pedirlo (`WorkspaceFeatures`): entonces `menu` no cambia nada.
            'alone' => $workspace->setting('cases.form.on') === true || CaseMenu::used([$workspace->id]) !== [],
        ];
    }
}
