<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Actions;

use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\AgentApps\Support\AppLimits;
use App\Domain\AgentApps\Support\AppState;
use App\Domain\AgentApps\Support\AppTool;
use App\Domain\AgentApps\Support\ToolCatalog;
use App\Domain\AgentApps\Support\ToolFields;
use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Intelligence\Ai\Support\LooseTools;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Prende, cambia y apaga **una** herramienta de una app conectada (0.90.0, docs/diseno/conexiones-abiertas.md §4 y §5): cuándo la usa el agente, si
 * consulta o cambia algo, con qué permiso y quién pone cada dato. Queda como una acción del agente (`type = mcp`) que guarda lo que la persona vio.
 *
 * - Se prende la que se estaba mirando (`seen`): si la app la cambió mientras tanto, se dice y se vuelve a mostrar.
 * - De a una por negocio (`AppLimits::alone`): dos personas a la vez no pasan del tope.
 * - Apagarla no borra lo que se escribió de ella; esa ya no cuenta para el tope de acciones.
 * - A una que la app le cambió el nombre (`was`) se le sigue llamando igual: es la misma acción, con su clave, su historial y los procedimientos
 *   que la nombran.
 */
final class SetAppTool
{
    /** Un dato que se llama así es una clave: no se escribe aquí ni se le pide a un cliente. */
    private const SECRET = '/(?:^|_)(?:api_?key|access_?key|secret|token|password|passwd|contrasena|clave)(?:$|_)/';

    private const FIXED_MAX = 500;

    /** Los que una persona puede dejar siempre igual: los de un solo valor. */
    public const SIMPLE = ['string', 'number', 'integer', 'boolean', 'date', 'datetime', 'enum'];

    public function __construct(private readonly SaveAgentAction $save, private readonly RecordAuditLog $audit) {}

    /** @param  array<string, mixed>  $input  `{tool, was?, seen, name, when, kind, permission, data?: {<dato>: {label?, from?, value?}}}` */
    public function on(Workspace $workspace, AgentApp $app, array $input, ?string $userId): AgentAction
    {
        $data = Validator::make($input, [
            'tool' => ['required', 'string', 'max:200'],
            'was' => ['sometimes', 'nullable', 'string', 'max:200'],
            'seen' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:'.AgentAction::NAME_MAX],
            'when' => ['required', 'string', 'max:'.AgentAction::WHEN_MAX],
            'kind' => ['required', Rule::in(AgentAction::KINDS)],
            'permission' => ['required', Rule::in(AgentAction::PERMISSIONS)],
            'data' => ['sometimes', 'nullable', 'array', 'max:'.ToolFields::MAX],
            'data.*.label' => ['sometimes', 'nullable', 'string', 'max:60'],
            'data.*.from' => ['sometimes', 'nullable', Rule::in(['agent', ...AppTool::FILLS])],
        ], [], ['name' => __('el nombre'), 'when' => __('cuándo la usa'), 'kind' => __('qué hace'), 'permission' => __('el permiso'), 'data.*.label' => __('el nombre del dato')])->validate();
        $tool = $app->tool($data['tool']) ?? throw ValidationException::withMessages(['tool' => __('Esa herramienta ya no está en :app.', ['app' => $app->name])]);
        if ($tool['why'] !== null) {
            throw ValidationException::withMessages(['tool' => (string) ToolCatalog::why($tool['why'])]);
        }
        if (! hash_equals((string) $tool['hash'], $data['seen'])) {
            throw ValidationException::withMessages(['seen' => __(':app cambió esta herramienta mientras la mirabas. Ya te la mostramos como está ahora: revísala y préndela.', ['app' => $app->name])]);
        }
        [$labels, $fill] = self::data($tool['fields'], (array) ($input['data'] ?? []));

        $action = AppLimits::alone($workspace->id, function () use ($workspace, $app, $tool, $data, $labels, $fill, $userId): AgentAction {
            $action = self::actionOf($app, $tool['name']) ?? self::renamed($app, $data['was'] ?? null, $tool['name']);
            if ($action?->status !== 'active' && AppLimits::left($workspace->id) <= 0) {
                throw ValidationException::withMessages(['status' => AppLimits::full()]);
            }
            $name = trim($data['name']);
            $hash = AgentAction::fingerprint('mcp', [$app->id, $tool['name'], $tool['fields'], $data['kind'], $fill]);
            $before = $action?->status;
            $action = $this->save->store($workspace, $action, 'mcp', [
                'key' => $action->key ?? SaveAgentAction::keyFor($workspace->id, $name), 'name' => $name, 'when' => trim($data['when']), 'kind' => $data['kind'], 'permission' => $data['permission'],
                'agent_app_id' => $app->id, 'fields' => [], 'request' => self::app($app) + ['tool' => $tool['name'], 'seen' => $tool, 'labels' => $labels, 'fill' => $fill],
            ], $hash, $userId);
            $this->turn($action, 'active', $before ?? 'draft', $userId);
            if ($app->status !== 'on') {
                AppState::rest($app, collect([$action]));
            }

            return $action;
        });
        LooseTools::forget($workspace->id);

        return $action;
    }

    public function off(Workspace $workspace, AgentAction $action, ?string $userId): AgentAction
    {
        AppLimits::alone($workspace->id, function () use ($action, $userId): void {
            $action->refresh();
            if (AppTool::of($action)->change !== null) {
                // Decidió dejarla apagada: ya no espera que la revisen. Si algún día la prende, la ve como sea ese día.
                $action->forceFill(['request' => array_diff_key((array) $action->request, ['change' => 1])])->save();
            }
            $this->turn($action, 'paused', $action->status, $userId);
        });
        LooseTools::forget($workspace->id);

        return $action;
    }

    /** La acción de esa herramienta, si alguien la prendió alguna vez. Por su nombre exacto: «get» y «Get» son dos. */
    public static function actionOf(AgentApp $app, string $tool): ?AgentAction
    {
        return AppState::actions($app)->first(fn (AgentAction $a): bool => AppTool::of($a)->name === $tool);
    }

    /** La acción de la que se llamaba `$was`, si la app le cambió el nombre a `$tool` (`ToolChange::renamed`). */
    private static function renamed(AgentApp $app, ?string $was, string $tool): ?AgentAction
    {
        $action = $was !== null ? self::actionOf($app, $was) : null;

        return $action !== null && (AppTool::of($action)->change['name'] ?? null) === $tool ? $action : null;
    }

    /**
     * Lo de la app que cada acción lleva consigo, para no buscarla fila por fila.
     *
     * @return array{app: array{name: string, service: string, auth: string}}
     */
    public static function app(AgentApp $app): array
    {
        return ['app' => ['name' => $app->name, 'service' => $app->service, 'auth' => $app->auth]];
    }

    public static function looksSecret(string $key): bool
    {
        return preg_match(self::SECRET, strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $key))) === 1;
    }

    private function turn(AgentAction $action, string $status, string $before, ?string $userId): void
    {
        if ($action->status !== $status) {
            // Lo decidió una persona: las fallas de antes ya no cuentan.
            $action->forceFill(['status' => $status, 'updated_by' => $userId] + ActionHealth::CLEAN)->save();
        }
        if ($status !== 'active') {
            SaveAgentAction::expirePending($action);
        }
        if ($before !== $status) {
            $this->audit->handle('agent.action_status', $action, ['before' => ['status' => $before], 'after' => ['status' => $status]], $action->workspace_id, null, $userId);
        }
    }

    /**
     * Cómo se llama cada dato y quién lo pone, revisado: solo de los que la herramienta pide.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<array-key, mixed>  $given
     * @return array{0: array<string, string>, 1: array<string, array{from: string, value?: mixed}>}
     */
    private static function data(array $fields, array $given): array
    {
        $labels = $fill = [];
        foreach ($fields as $f) {
            $d = is_array($given[$f['key']] ?? null) ? $given[$f['key']] : [];
            $label = is_string($d['label'] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $d['label'])) : '';
            if ($label !== '' && $label !== $f['label']) {
                $labels[$f['key']] = $label;
            }
            $shown = $label !== '' ? $label : $f['label'];
            $from = $d['from'] ?? 'agent';
            if ($f['type'] === 'const' || $from === 'agent' || ! is_string($from)) {
                continue;
            }
            $at = 'data.'.$f['key'].'.value';
            if ($from !== 'fixed') {
                if ($f['type'] !== 'string') {
                    throw ValidationException::withMessages(['data.'.$f['key'].'.from' => __('«:label» no es un texto: ese dato no puede salir de la ficha del cliente.', ['label' => $shown])]);
                }
                $fill[$f['key']] = ['from' => $from];

                continue;
            }
            if (! in_array($f['type'], self::SIMPLE, true)) {
                throw ValidationException::withMessages(['data.'.$f['key'].'.from' => __('«:label» lleva varios valores: ese dato lo pone tu agente.', ['label' => $shown])]);
            }
            if (self::looksSecret($f['key'])) {
                throw ValidationException::withMessages([$at => __('«:label» parece una clave. No la escribas aquí: la clave de una app va al conectarla, que es donde se guarda protegida.', ['label' => $shown])]);
            }
            $raw = is_string($d['value'] ?? null) ? mb_substr($d['value'], 0, self::FIXED_MAX) : ($d['value'] ?? null);
            [$values, $problem] = ToolFields::values([['label' => $shown, 'required' => true, 'nullable' => false] + $f], [$f['key'] => $raw]);
            if ($problem !== null) {
                throw ValidationException::withMessages([$at => $problem['missing'] ? __('Escribe qué va siempre en «:label».', ['label' => $shown]) : __('«:label» tiene que ser :what.', ['label' => $shown, 'what' => self::what($f)])]);
            }
            $fill[$f['key']] = ['from' => 'fixed', 'value' => $values[$f['key']]];
        }

        return [$labels, $fill];
    }

    /** @param  array<string, mixed>  $f */
    private static function what(array $f): string
    {
        return match ($f['type']) {
            'number' => __('un número'), 'integer' => __('un número sin decimales'), 'boolean' => __('sí o no'), 'date' => __('una fecha, como 2026-12-31'), 'datetime' => __('una fecha con su hora, como 2026-12-31T15:00'),
            'enum' => __('una de estas opciones: :options', ['options' => Str::limit(implode(', ', array_map(fn (mixed $o): string => is_bool($o) ? ($o ? 'true' : 'false') : (string) $o, $f['options'])), 160, '…')]),
            default => __('un texto'),
        };
    }
}
