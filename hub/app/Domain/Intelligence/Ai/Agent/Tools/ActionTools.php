<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Tools;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Support\ActionCaller;
use App\Domain\Intelligence\Ai\Agent\Support\ActionConfirmationIds;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Intelligence\Ai\Agent\Support\ActionTemplate;
use App\Domain\Intelligence\Ai\Agent\Support\ActionValues;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use Illuminate\Support\Facades\Cache;

/**
 * Las acciones propias como herramientas del agente (0.22.0, docs/diseno/acciones-revisor.md §3.2): una por acción
 * activa (`action_<key>`; en «Pruébalo», también las de borrador). Al llamarla:
 *
 * 1. Revisa tipos y obligatorios; un dato «lo dice el cliente» que no aparece en lo que escribió se rechaza sin llamar.
 * 2. Topes: `igr-ai.actions.per_conversation_hour` por chat y hora y `igr-ai.actions.daily_limit` por espacio de trabajo
 *    y día (`ws:{id}:actions:{día}`).
 * 3. `read`: llama (`ActionCaller`) y devuelve los valores, que son hechos del turno para `ReplyGuard`.
 * 4. `write`: **no** llama. Deja la ejecución esperando la confirmación del cliente con los botones «Sí, confirmar» y
 *    «No» (`ActionConfirmationIds`) y devuelve el resumen; la llamada la hace `ActionConfirmationReply` cuando el cliente
 *    confirma. En la prueba queda `simulated` con lo que se habría enviado.
 *
 * Una acción pausada porque su sistema falla (0.87.0, `ActionHealth`) no se ofrece, tampoco en «Pruébalo»: el turno sabe
 * cuáles son (`AgentRun::$restingActions`). Lo que pasa en cada uso real se anota ahí; la prueba no cuenta.
 */
final class ActionTools
{
    public function __construct(private readonly ActionCaller $caller, private readonly ActionHealth $health) {}

    /** @return list<AiTool> */
    public function for(AgentRun $run): array
    {
        $actions = AgentAction::query()->where('workspace_id', $run->workspace->id)
            ->whereIn('status', $run->isTest ? ['active', 'draft'] : ['active'])->orderBy('created_at')->limit(50)->get();
        $tools = [];
        $run->restingActions = [];
        foreach ($actions as $action) {
            if (ActionHealth::resting($action)) {
                if ($run->settings->allowsTool($action->toolName()) && in_array($action->key, $run->agent->actions ?? [$action->key], true)) {
                    $run->restingActions[] = $action->name;
                }

                continue;
            }
            $tools[] = $this->tool($run, $action);
        }

        return $tools;
    }

    private function tool(AgentRun $run, AgentAction $action): AiTool
    {
        $description = trim($action->name.'. '.$action->when);
        if ($action->kind === 'write') {
            $description .= ' Cambia algo: el cliente debe confirmar.';
        }

        return new AiTool($action->toolName(), mb_substr($description, 0, 1000), self::schema($action),
            fn (array $in): array => $this->handle($run, $action, $in));
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function handle(AgentRun $run, AgentAction $action, array $in): array
    {
        [$values, $problem] = ActionValues::coerce($action, $in);
        if ($problem !== null) {
            return ['ok' => false, 'note' => $problem['missing'] ? 'Pídele ese dato al cliente antes de usar esta herramienta: '.$problem['message'] : $problem['message'].' Pídele el dato correcto al cliente.'];
        }
        if (ActionValues::notFromCustomer($action, $values, $run->customerTexts) !== null) {
            $this->record($run, $action, 'rejected', $values, ['error' => 'not_from_customer']);

            return ['ok' => false, 'note' => 'Pídele ese dato al cliente'];
        }
        if (($limited = $this->limited($run)) !== null) {
            return ['ok' => false, 'note' => $limited];
        }
        $vars = $run->isTest ? ActionValues::sampleContext($values) : ActionValues::context($values, $run->contact, $run->conversation);
        // Un valor `.` o `..` cambiaría la ruta de la llamada (0.67.0, seguridad E10): no se llama.
        if (ActionTemplate::dotSegment($action->requestSpec()['url'], $vars) !== null) {
            $this->record($run, $action, 'rejected', $values, ['error' => 'unsafe_url']);

            return ['ok' => false, 'note' => 'Un dato no tiene un valor válido. Pídele el dato correcto al cliente.'];
        }

        return $action->kind === 'write' ? $this->ask($run, $action, $values, $vars) : $this->read($run, $action, $values, $vars);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $vars
     * @return array<string, mixed>
     */
    private function read(AgentRun $run, AgentAction $action, array $values, array $vars): array
    {
        $outcome = $this->caller->call($action, $vars);
        $this->record($run, $action, $outcome->ok ? 'succeeded' : 'failed', $values, [
            'output' => AgentActionRun::clip($outcome->values), 'http_status' => $outcome->httpStatus, 'ms' => $outcome->ms, 'error' => $outcome->error, 'executed_at' => now(),
        ]);
        // Varias fallas en la misma respuesta son una sola para la salud de la acción; si al intentarlo otra vez contesta, eso sí se
        // anota. Las pruebas no cuentan (0.87.0).
        if (! $run->isTest && (ActionHealth::fault($outcome) === null || ! isset($run->failedActions[$action->id]))) {
            $this->health->record($action, $outcome);
        }
        if (! $outcome->ok) {
            if (ActionHealth::fault($outcome) === null) {
                return ['ok' => false, 'error' => $outcome->error,
                    'note' => 'El sistema del negocio contestó, pero no encontró ese dato o no lo aceptó. Pídele al cliente que lo revise; si está bien, ofrécele pasarle con una persona. No inventes el resultado.'];
            }
            $run->failedActions[$action->id] = true;

            return ['ok' => false, 'error' => $outcome->error,
                'note' => 'El sistema del negocio no respondió ahora. Díselo al cliente con honestidad, sin inventar el dato, y ofrécele intentarlo más tarde o pasarle con una persona.'];
        }

        return ['ok' => true, 'values' => $outcome->values, 'note' => 'Son los datos del sistema del negocio en este momento: úsalos tal cual, sin agregar cifras.'];
    }

    /**
     * Una acción que cambia algo: queda esperando la confirmación del cliente (o simulada en la prueba).
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $vars
     * @return array<string, mixed>
     */
    private function ask(AgentRun $run, AgentAction $action, array $values, array $vars): array
    {
        $summary = ActionTemplate::text((string) $action->confirm_template, $vars);
        if ($run->isTest || $run->conversation === null) {
            $spec = $action->requestSpec();
            $wouldSend = ['method' => $spec['method'], 'url' => ActionTemplate::url($spec['url'], $vars),
                'body' => $spec['method'] !== 'GET' && $spec['body'] !== null ? ActionTemplate::body($spec['body'], $vars) : null];
            $simulated = $this->record($run, $action, 'simulated', $values, ['output' => AgentActionRun::clip(['would_send' => $wouldSend])]);
            $run->interactive = self::buttons($summary, $simulated->id);

            return ['needs_confirmation' => true, 'summary' => $summary, 'simulated' => true,
                'note' => 'Es una prueba: no se cambió nada. Muéstrale este resumen y pídele que confirme con los botones; no digas que ya quedó hecho.'];
        }
        // Una sola espera por acción en el chat: la nueva reemplaza a la vieja.
        AgentActionRun::query()->where('workspace_id', $run->workspace->id)->where('conversation_id', $run->conversation->id)
            ->where('action_id', $action->id)->where('status', 'awaiting_confirmation')->update(['status' => 'expired', 'updated_at' => now()]);
        $pending = $this->record($run, $action, 'awaiting_confirmation', $values, [
            'expires_at' => now()->addMinutes(max(1, (int) config('igr-ai.actions.confirm_minutes', 30))),
        ]);
        $run->interactive = self::buttons($summary, $pending->id);

        return ['needs_confirmation' => true, 'summary' => $summary,
            'note' => 'Muéstrale este resumen y pídele que confirme con los botones; no digas que ya quedó hecho'];
    }

    /** @return array<string, mixed> */
    private static function buttons(string $summary, string $runId): array
    {
        return WhatsAppInteractive::buttons($summary !== '' ? $summary : __('¿Confirmas?'), [
            ['id' => ActionConfirmationIds::yes($runId), 'title' => __('Sí, confirmar')],
            ['id' => ActionConfirmationIds::no($runId), 'title' => __('No')],
        ]);
    }

    /** Un tope alcanzado (con la nota para el modelo) o null. */
    private function limited(AgentRun $run): ?string
    {
        if ($run->conversation !== null) {
            $recent = AgentActionRun::query()->where('workspace_id', $run->workspace->id)->where('conversation_id', $run->conversation->id)
                ->where('status', '!=', 'rejected')->where('created_at', '>=', now()->subHour())->count();
            if ($recent >= max(1, (int) config('igr-ai.actions.per_conversation_hour', 10))) {
                return 'Ya usaste muchas acciones en esta conversación en la última hora. No la uses otra vez ahora: ofrécele pasarle con una persona.';
            }
        }
        $key = 'ws:'.$run->workspace->id.':actions:'.now()->format('Ymd');
        Cache::add($key, 0, now()->addDays(2));
        if ((int) Cache::increment($key) > max(1, (int) config('igr-ai.actions.daily_limit', 2000))) {
            return 'Por hoy no se pueden usar más acciones. Díselo con honestidad y ofrécele pasarle con una persona.';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $extra
     */
    private function record(AgentRun $run, AgentAction $action, string $status, array $values, array $extra = []): AgentActionRun
    {
        $row = AgentActionRun::query()->create([
            'workspace_id' => $run->workspace->id, 'action_id' => $action->id, 'action_key' => $action->key, 'action_name' => $action->name, 'kind' => $action->kind,
            'conversation_id' => $run->conversation?->id, 'contact_id' => $run->contact?->id, 'turn_id' => $run->turnId, 'status' => $status, 'input' => $values, 'is_test' => $run->isTest,
        ] + $extra);
        if (! $run->isTest && in_array($status, ['succeeded', 'failed', 'awaiting_confirmation'], true)) {
            AgentAction::query()->whereKey($action->id)->toBase()->increment('uses_count', 1, ['last_used_at' => now()]);
        }
        if ($run->conversation !== null && ! $run->isTest) {
            ConversationEvent::record($run->workspace->id, $run->conversation->id, 'action', 'ai', AgentActionRun::eventData($row));
        }

        return $row;
    }

    /**
     * El esquema estricto con los campos: todos en `required` (modo estricto) y los opcionales admiten null.
     *
     * @return array<string, mixed>
     */
    private static function schema(AgentAction $action): array
    {
        $properties = [];
        foreach ($action->fieldList() as $f) {
            $type = match ($f['type']) {
                'number' => 'number', 'integer' => 'integer', 'boolean' => 'boolean', default => 'string',
            };
            $description = $f['label'].($f['description'] !== null ? ': '.$f['description'] : '')
                .($f['type'] === 'date' ? ' (AAAA-MM-DD)' : '')
                .($f['from_customer'] ? ' (tal cual lo escribió el cliente; si no lo ha dicho, pídeselo)' : '');
            $property = ['type' => $f['required'] ? $type : [$type, 'null'], 'description' => mb_substr($description, 0, 400)];
            if ($f['type'] === 'enum') {
                $property['enum'] = $f['required'] ? $f['options'] : [...$f['options'], null];
            }
            $properties[$f['key']] = $property;
        }

        return ['type' => 'object', 'properties' => (object) $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }
}
