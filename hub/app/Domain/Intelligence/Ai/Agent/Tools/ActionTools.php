<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Tools;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunner;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunners;
use App\Domain\Intelligence\Ai\Agent\Runners\AnswersFromCopy;
use App\Domain\Intelligence\Ai\Agent\Runners\DoneOnce;
use App\Domain\Intelligence\Ai\Agent\Runners\LooseSchema;
use App\Domain\Intelligence\Ai\Agent\Runners\SaysWhyRefused;
use App\Domain\Intelligence\Ai\Agent\Support\ActionConfirmationIds;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Intelligence\Ai\Agent\Support\ActionValues;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\TeamApproval;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Las acciones propias como herramientas del agente (0.22.0, docs/diseno/acciones-revisor.md §3.2): una por acción
 * activa (`action_<key>`; en «Pruébalo», también las de borrador). Al llamarla:
 *
 * 1. Revisa tipos y obligatorios; un dato «lo dice el cliente» que no aparece en lo que escribió se rechaza sin llamar.
 * 2. Topes: `igr-ai.actions.per_conversation_hour` por chat y hora y `igr-ai.actions.daily_limit` por espacio de trabajo
 *    y día (`ws:{id}:actions:{día}`).
 * 3. Lo que sigue lo dice su **permiso** (0.90.0, docs/diseno/conexiones-abiertas.md §5), no si cambia algo:
 *    - `alone`: la hace (`ActionRunner::run`) y devuelve los valores, que son hechos del turno para `ReplyGuard`. Si cambia algo,
 *      queda anotada **antes** de hacerse y la misma con los mismos datos no se repite en el día.
 *    - `customer`: **no** la hace. Deja la ejecución esperando la confirmación del cliente con los botones «Sí, confirmar» y «No»
 *      (`ActionConfirmationIds`) y devuelve el resumen; la hace `ActionConfirmationReply` cuando el cliente confirma.
 *    - `team`: **no** la hace. La autoriza una persona, con sus datos a la vista (`TeamApproval`, `Actions\DecideApproval`).
 *
 *    En «Pruébalo», lo que cambia algo queda `simulated` con lo que se habría enviado, con cualquier permiso.
 *
 * Quien sabe hacer cada tipo es su `ActionRunner`; de un tipo que esta versión no conoce no se ofrece la herramienta.
 *
 * Lo que el agente ya sabía hacer (un cupón, un cobro, una cita: `Support\OwnThings`) entra por `own()` cuando no lo hace como siempre:
 * el mismo permiso, los mismos topes y las mismas preguntas, sin una fila en `ai_agent_actions`.
 *
 * Una acción pausada porque su sistema falla (0.87.0, `ActionHealth`) no se ofrece, tampoco en «Pruébalo»: el turno sabe
 * cuáles son (`AgentRun::$restingActions`). Lo que pasa en cada uso real se anota ahí; la prueba no cuenta.
 */
final class ActionTools
{
    /** Una que cambia algo no se repite con los mismos datos en el mismo chat antes de estas horas. */
    private const ONCE_HOURS = 24;

    public function __construct(private readonly ActionRunners $runners, private readonly ActionHealth $health, private readonly TeamApproval $approval) {}

    /** @return list<AiTool> */
    public function for(AgentRun $run): array
    {
        $actions = AgentAction::query()->with('sheetLink')->where('workspace_id', $run->workspace->id)
            ->whereIn('status', $run->isTest ? ['active', 'draft'] : ['active'])->orderBy('created_at')->limit(50)->get();
        $tools = [];
        $run->restingActions = [];
        foreach ($actions as $action) {
            $runner = $this->runners->for($action);
            if ($runner === null) {
                continue;
            }
            if (ActionHealth::resting($action)) {
                if ($run->settings->allowsTool($action->toolName()) && in_array($action->key, $run->agent->actions ?? [$action->key], true)) {
                    $run->restingActions[] = $action->name;
                }

                continue;
            }
            $tools[] = $this->tool($run, $action, $runner);
        }

        return $tools;
    }

    private function tool(AgentRun $run, AgentAction $action, ActionRunner $runner): AiTool
    {
        $changes = $action->kind === 'write';
        $permission = match (true) {
            $action->permission === 'team' => ' La autoriza una persona del equipo antes de hacerse.',
            $action->permission === 'customer' => $changes ? ' Cambia algo: el cliente debe confirmar.' : ' Antes de hacerla, el cliente debe confirmar.',
            default => $changes ? ' Cambia algo en el momento: úsala solo si la persona lo pidió y ya tienes todos los datos.' : '',
        };

        return new AiTool($action->toolName(), mb_substr(trim($action->name.'. '.$action->when).$permission, 0, 1000), $runner->schema($action),
            fn (array $in): array => $this->handle($run, $action, $runner, $in), strict: ! $runner instanceof LooseSchema);
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function handle(AgentRun $run, AgentAction $action, ActionRunner $runner, array $in): array
    {
        [$values, $problem] = $runner->values($action, $in);
        if ($problem !== null) {
            return ['ok' => false, 'note' => $problem['missing'] ? 'Pídele ese dato al cliente antes de usar esta herramienta: '.$problem['message'] : $problem['message'].' Pídele el dato correcto al cliente.'];
        }
        if (ActionValues::notFromCustomer($action, $values, $run->customerTexts) !== null) {
            $this->record($run, $action, 'rejected', $values, ['error' => 'not_from_customer']);

            return ['ok' => false, 'note' => 'Pídele ese dato al cliente'];
        }
        if (($limited = $this->limited($run, $runner instanceof AnswersFromCopy)) !== null) {
            return ['ok' => false, 'note' => $limited];
        }
        $call = $run->isTest ? ActionCall::sample($action, $values) : ActionCall::for($action, $values, $run->contact, $run->conversation, profile: ! $run->hidesProfile());
        if (($refused = $runner->refuses($call)) !== null) {
            $this->record($run, $action, 'rejected', $values, ['error' => $refused]);

            return ['ok' => false, 'note' => ($runner instanceof SaysWhyRefused ? $runner->whyRefused($call) : null) ?? 'Un dato no tiene un valor válido. Pídele el dato correcto al cliente.'];
        }
        if ($runner instanceof DoneOnce && ! $run->isTest && ($done = $runner->done($call)) !== null) {
            return $this->before($run, $call, $done);
        }

        return match ($action->permission) {
            'customer' => $this->askCustomer($run, $runner, $call),
            'team' => $this->askTeam($run, $runner, $call),
            default => $action->kind === 'write' ? $this->change($run, $runner, $call) : $this->read($run, $runner, $call),
        };
    }

    /**
     * Lo mismo ya se hizo para esa persona (`DoneOnce`): ni se le pregunta otra vez ni se repite.
     *
     * @return array<string, mixed>
     */
    private function before(AgentRun $run, ActionCall $call, ActionOutcome $done): array
    {
        // Al historial de la acción, no al chat: ahí ya está lo que el agente le contestó.
        $this->record($run, $call->action, 'rejected', $call->values, ['error' => $done->ok ? 'already_done' : (string) $done->error], announce: false);

        return $done->ok
            ? ['ok' => true, 'already_done' => true, 'values' => $done->values, 'note' => $done->note ?? 'Esto mismo ya quedó hecho antes: no se repitió. Díselo así.']
            : ['ok' => false, 'error' => $done->error, 'note' => $done->note ?? 'Esto mismo ya se pidió y todavía no se sabe si quedó hecho. No lo intentes otra vez: pásale el chat a una persona (action_failed).'];
    }

    /**
     * Lo que ya sabía hacer, con el permiso que eligió el negocio (0.90.0). Los datos los armó su herramienta con lo que dicen la
     * tienda, la lista de cobros o la agenda: aquí no se revisan contra lo que escribió la persona.
     *
     * @param  AgentAction  $action  de `OwnThings::action`, sin guardar
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function own(AgentRun $run, AgentAction $action, array $values): array
    {
        $runner = $this->runners->for($action);
        if ($runner === null) {
            return ['ok' => false, 'note' => 'Esto lo hace una persona del equipo: pásale el chat (needs_person).'];
        }
        if (($limited = $this->limited($run)) !== null) {
            return ['ok' => false, 'note' => $limited];
        }
        $call = $run->isTest ? ActionCall::sample($action, $values) : ActionCall::for($action, $values, $run->contact, $run->conversation, profile: ! $run->hidesProfile());

        return match ($action->permission) {
            'customer' => $this->askCustomer($run, $runner, $call),
            'team' => $this->askTeam($run, $runner, $call),
            default => $this->change($run, $runner, $call),
        };
    }

    /**
     * Consulta y contesta con el dato.
     *
     * @return array<string, mixed>
     */
    private function read(AgentRun $run, ActionRunner $runner, ActionCall $call): array
    {
        $action = $call->action;
        $outcome = self::run($runner, $call);
        $this->record($run, $action, $outcome->ok ? 'succeeded' : 'failed', $call->values, self::result($outcome));
        $this->healthOf($run, $action, $outcome);
        if (! $outcome->ok) {
            if (ActionHealth::fault($outcome) === null) {
                return ['ok' => false, 'error' => $outcome->error,
                    'note' => $outcome->note ?? 'El sistema del negocio contestó, pero no encontró ese dato o no lo aceptó. Pídele al cliente que lo revise; si está bien, ofrécele pasarle con una persona. No inventes el resultado.'];
            }

            return ['ok' => false, 'error' => $outcome->error,
                'note' => 'El sistema del negocio no respondió ahora. Díselo al cliente con honestidad, sin inventar el dato, y ofrécele intentarlo más tarde o pasarle con una persona.'];
        }

        // `found`: una búsqueda que contestó y no encontró nada no respalda ninguna cifra (`ReplyGuard`, 0.90.0).
        return ['ok' => true] + ($outcome->found === null ? [] : ['found' => $outcome->found])
            + ['values' => $outcome->values, 'note' => $outcome->note ?? 'Son los datos del sistema del negocio en este momento: úsalos tal cual, sin agregar cifras.'];
    }

    /**
     * Cambia algo sin preguntar, porque el negocio eligió «La usa sola» (0.90.0). La ejecución queda escrita antes de hacerse: con su id,
     * el otro sistema no la repite, y si el proceso se corta, `igr:agent:actions-expire` la pasa al equipo sin intentarla otra vez.
     *
     * @return array<string, mixed>
     */
    private function change(AgentRun $run, ActionRunner $runner, ActionCall $call): array
    {
        $action = $call->action;
        if ($run->isTest || $run->conversation === null) {
            $this->simulate($run, $runner, $call);

            return ['ok' => true, 'simulated' => true, 'summary' => $runner->summary($call), 'note' => 'Es una prueba: no se cambió nada en el sistema del negocio. Responde como si hubiera quedado hecho y di que es una prueba.'];
        }
        // Quien sabe si lo mismo ya se hizo ya lo miró (`DoneOnce`): «otro igual» puede ir más de una vez.
        if (! $runner instanceof DoneOnce && ($before = self::alreadyDone($run, $call)) !== null) {
            return self::notAgain($before);
        }
        $row = $this->record($run, $action, 'confirmed', $call->values, ['confirmed_at' => now()], announce: false);
        $outcome = self::run($runner, $call->withRun($row->id));
        $row->forceFill(['status' => $outcome->ok ? 'succeeded' : 'failed'] + self::result($outcome))->save();
        ConversationEvent::record($run->workspace->id, $run->conversation->id, 'action', 'ai', AgentActionRun::eventData($row));
        $this->healthOf($run, $action, $outcome);
        if (! $outcome->ok && ! $action->exists && $outcome->why !== null) {
            // Lo propio sabe por qué no se pudo, y no quedó nada a medias (0.90.0).
            return ['ok' => false, 'error' => $outcome->error, 'note' => 'No quedó hecho: '.$outcome->why.' Díselo a la persona con tus palabras y ofrécele lo que sí se puede o pasarle con alguien del equipo.'];
        }
        if (! $outcome->ok) {
            return ['ok' => false, 'error' => $outcome->error, 'note' => ActionHealth::fault($outcome) === null
                ? $outcome->note ?? 'El sistema del negocio contestó, pero no aceptó esos datos: no quedó hecho. Pídele al cliente que los revise; si están bien, pásale con una persona. No digas que quedó hecho.'
                : 'No se pudo comprobar que quedara hecho. No digas que quedó hecho ni lo intentes otra vez: dile al cliente que una persona del equipo lo revisa y pásale el chat (action_failed).'];
        }

        return ['ok' => true, 'values' => $outcome->values, 'note' => $outcome->note ?? 'Ya quedó hecho. Díselo al cliente con estos datos, sin agregar cifras.'];
    }

    /**
     * Queda esperando la confirmación del cliente (o simulada en la prueba).
     *
     * @return array<string, mixed>
     */
    private function askCustomer(AgentRun $run, ActionRunner $runner, ActionCall $call): array
    {
        $action = $call->action;
        $summary = $runner->summary($call);
        if ($run->isTest || $run->conversation === null) {
            $run->interactive = self::buttons($summary, $this->simulate($run, $runner, $call)->id);

            return ['needs_confirmation' => true, 'summary' => $summary, 'simulated' => true,
                'note' => 'Es una prueba: no se cambió nada. Muéstrale este resumen y pídele que confirme con los botones; no digas que ya quedó hecho.'];
        }
        // Una sola espera por acción en el chat: la nueva reemplaza a la vieja.
        AgentActionRun::query()->where('workspace_id', $run->workspace->id)->where('conversation_id', $run->conversation->id)
            ->where(fn (Builder $q) => self::sameAction($q, $action))->where('status', 'awaiting_confirmation')->update(['status' => 'expired', 'updated_at' => now()]);
        $pending = $this->record($run, $action, 'awaiting_confirmation', $call->values, [
            'expires_at' => now()->addMinutes(max(1, (int) config('igr-ai.actions.confirm_minutes', 30))),
        ]);
        $run->interactive = self::buttons($summary, $pending->id);

        return ['needs_confirmation' => true, 'summary' => $summary,
            'note' => 'Muéstrale este resumen y pídele que confirme con los botones; no digas que ya quedó hecho'];
    }

    /**
     * Lo mismo que ya espera el sí de la persona, otra vez a la vista (0.93.0): la misma espera, así que sirven los botones de los dos mensajes.
     *
     * @return array<string, mixed>
     */
    public function again(AgentRun $run, AgentAction $action, AgentActionRun $pending): array
    {
        $runner = $this->runners->for($action);
        if ($runner === null) {
            return ['ok' => false, 'note' => 'Esto lo hace una persona del equipo: pásale el chat (needs_person).'];
        }
        $summary = $runner->summary(ActionCall::for($action, (array) ($pending->input ?? []), $run->contact, $run->conversation, $pending->id, ! $run->hidesProfile()));
        $pending->forceFill(['expires_at' => now()->addMinutes(max(1, (int) config('igr-ai.actions.confirm_minutes', 30)))])->save();
        $run->interactive = self::buttons($summary, $pending->id);

        return ['needs_confirmation' => true, 'summary' => $summary, 'note' => 'Ya se lo habías mostrado y no ha contestado. Muéstrale este resumen y pídele que confirme con los botones; no digas que ya quedó hecho'];
    }

    /**
     * La autoriza el equipo: aquí solo se pide (`TeamApproval`). Lo que ya se hizo igual en este chat no se vuelve a pedir.
     *
     * @return array<string, mixed>
     */
    private function askTeam(AgentRun $run, ActionRunner $runner, ActionCall $call): array
    {
        if ($run->isTest || $run->conversation === null) {
            $this->simulate($run, $runner, $call);
        } elseif ($call->action->kind === 'write' && ! $runner instanceof DoneOnce && ($before = self::alreadyDone($run, $call)) !== null) {
            return self::notAgain($before);
        }

        return $this->approval->ask($run, $call, $runner);
    }

    /** @return array<string, mixed> */
    private static function notAgain(AgentActionRun $before): array
    {
        return $before->status === 'succeeded'
            ? ['ok' => true, 'already_done' => true, 'values' => (array) ($before->output ?? []), 'note' => 'Esto mismo ya quedó hecho antes en este chat: no se repitió. Díselo así; si de verdad quiere otro igual, pásale el chat a una persona.']
            : ['ok' => false, 'note' => 'Esto mismo ya se pidió y todavía no se sabe si quedó hecho. No lo intentes otra vez: pásale el chat a una persona (action_failed).'];
    }

    /** «Pruébalo»: lo que se habría hecho, sin hacerlo. */
    private function simulate(AgentRun $run, ActionRunner $runner, ActionCall $call): AgentActionRun
    {
        return $this->record($run, $call->action, 'simulated', $call->values, ['output' => AgentActionRun::clip(['would_send' => $runner->preview($call)])]);
    }

    /** Quien la hace no debería lanzar nunca; si lo hace, no se sabe si quedó hecho, y así se trata. */
    public static function run(ActionRunner $runner, ActionCall $call): ActionOutcome
    {
        try {
            return $runner->run($call);
        } catch (Throwable $e) {
            report($e);

            return ActionOutcome::failed('no_result', 0);
        }
    }

    /**
     * La misma acción con los mismos datos que ya se hizo (o está a medias) en este chat, o null. También la que falló sin saberse si quedó hecha
     * (Notion lo dice así de una fila que quizá guardó): repetirla la haría dos veces.
     */
    private static function alreadyDone(AgentRun $run, ActionCall $call): ?AgentActionRun
    {
        // Los datos van cifrados: se comparan aquí. Un chat no hace más de `per_conversation_hour` por hora.
        return AgentActionRun::query()->where('workspace_id', $run->workspace->id)->where('conversation_id', $run->conversation?->id)->where(fn (Builder $q) => self::sameAction($q, $call->action))
            ->where(fn ($q) => $q->whereIn('status', ['succeeded', 'confirmed'])->orWhere(fn ($q) => $q->where('status', 'failed')->whereIn('error', ActionOutcome::UNSURE)))
            ->where('is_test', false)->where('created_at', '>=', now()->subHours(self::ONCE_HOURS))
            ->orderByDesc('created_at')->limit(50)->get()->first(fn (AgentActionRun $r): bool => (array) ($r->input ?? []) == $call->values);
    }

    /**
     * Las ejecuciones de esa acción. Lo que el agente ya sabía hacer no tiene fila (0.90.0): se reconoce por su clave.
     *
     * @param  Builder<AgentActionRun>  $query
     */
    public static function sameAction(Builder $query, AgentAction $action): void
    {
        $action->exists ? $query->where('action_id', $action->id) : $query->whereNull('action_id')->where('action_key', $action->key);
    }

    /** @return array<string, mixed> lo que queda anotado en la ejecución */
    public static function result(ActionOutcome $outcome): array
    {
        return ['output' => AgentActionRun::clip($outcome->values), 'http_status' => $outcome->httpStatus, 'ms' => $outcome->ms, 'error' => $outcome->error, 'executed_at' => now()];
    }

    /**
     * Varias fallas en la misma respuesta son una sola para la salud de la acción; si al intentarlo otra vez contesta, eso sí se
     * anota. Las pruebas no cuentan (0.87.0).
     */
    private function healthOf(AgentRun $run, AgentAction $action, ActionOutcome $outcome): void
    {
        if (! $action->exists) {
            return; // lo propio no habla con un sistema que se pueda caer
        }
        $fault = ActionHealth::fault($outcome);
        if (! $run->isTest && ($fault === null || ! isset($run->failedActions[$action->id]))) {
            $this->health->record($action, $outcome);
        }
        if ($fault !== null) {
            $run->failedActions[$action->id] = true;
        }
    }

    /** @return array<string, mixed> */
    private static function buttons(string $summary, string $runId): array
    {
        return WhatsAppInteractive::buttons($summary !== '' ? $summary : __('¿Confirmas?'), [
            ['id' => ActionConfirmationIds::yes($runId), 'title' => __('Sí, confirmar')],
            ['id' => ActionConfirmationIds::no($runId), 'title' => __('No')],
        ]);
    }

    /**
     * Un tope alcanzado (con la nota para el modelo) o null. Las que contestan con una copia (`$copy`, 0.90.0) tienen el suyo y no gastan el de
     * las que llaman a otro sistema.
     */
    private function limited(AgentRun $run, bool $copy = false): ?string
    {
        if ($run->conversation !== null) {
            $copies = AgentAction::withTrashed()->where('workspace_id', $run->workspace->id)->whereIn('type', $this->runners->fromCopy())->select('id');
            $recent = AgentActionRun::query()->where('workspace_id', $run->workspace->id)->where('conversation_id', $run->conversation->id)
                ->where('status', '!=', 'rejected')->where('created_at', '>=', now()->subHour())
                ->where(fn ($q) => $copy ? $q->whereIn('action_id', $copies) : $q->whereNull('action_id')->orWhereNotIn('action_id', $copies))->count();
            if ($recent >= max(1, (int) ($copy ? config('igr-ai.actions.lookups_per_conversation_hour', 60) : config('igr-ai.actions.per_conversation_hour', 10)))) {
                return 'Ya usaste muchas acciones en esta conversación en la última hora. No la uses otra vez ahora: ofrécele pasarle con una persona.';
            }
        }
        if ($copy) {
            return null;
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
    private function record(AgentRun $run, AgentAction $action, string $status, array $values, array $extra = [], bool $announce = true): AgentActionRun
    {
        $row = AgentActionRun::query()->create([
            'workspace_id' => $run->workspace->id, 'action_id' => $action->exists ? $action->id : null, 'action_key' => $action->key, 'action_name' => $action->name, 'kind' => $action->kind,
            'conversation_id' => $run->conversation?->id, 'contact_id' => $run->contact?->id, 'turn_id' => $run->turnId, 'status' => $status, 'input' => $values, 'is_test' => $run->isTest,
        ] + $extra);
        if ($action->exists && ! $run->isTest && in_array($status, ['succeeded', 'failed', 'awaiting_confirmation', 'confirmed'], true)) {
            AgentAction::query()->whereKey($action->id)->toBase()->increment('uses_count', 1, ['last_used_at' => now()]);
        }
        if ($announce && $run->conversation !== null && ! $run->isTest) {
            ConversationEvent::record($run->workspace->id, $run->conversation->id, 'action', 'ai', AgentActionRun::eventData($row));
        }

        return $row;
    }
}
