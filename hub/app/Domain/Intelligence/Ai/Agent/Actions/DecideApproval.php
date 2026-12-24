<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Jobs\TellTeamAnswer;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunner;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Intelligence\Ai\Agent\Support\ActionTemplate;
use App\Domain\Intelligence\Ai\Agent\Support\AiServiceMessage;
use App\Domain\Intelligence\Ai\Agent\Support\ApprovalProblem;
use App\Domain\Intelligence\Ai\Agent\Support\ProposedAction;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestionConflict;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Intelligence\Ai\Agent\Tools\ActionTools;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Support\Facades\DB;

/**
 * Una persona decide lo que la IA pidió permiso para hacer (0.90.0, docs/diseno/conexiones-abiertas.md §5): «Hacerlo», «Cambiar algo»
 * o «No». «Hacerlo» hace **exactamente** lo que vio: los datos guardados al pedirlo, que la IA no vuelve a escribir.
 *
 * - Se hace **una** vez: quien llega de segundo lee quién decidió y qué pasó (`TeamQuestionConflict`), y dos toques de la misma persona
 *   son uno. La ejecución queda escrita antes de hacerse, con su id, y si el proceso se corta la revisa `igr:agent:actions-expire`.
 * - Si el cliente escribió después de que la IA lo pidió, quien autoriza lo tiene que haber leído (`$seen`).
 * - «Cambiar algo» pasa por las mismas reglas de la acción y deja el antes y el después.
 * - Lo que ya no se puede hacer lo dice, no falla. Una falla que no cambió nada deja la petición esperando para intentarlo otra vez;
 *   una que no se sabe si quedó hecha no se repite: el chat pasa a quien la autorizó para que lo revise.
 *
 * Después, la IA vuelve al chat y le cuenta al cliente cómo quedó (`TellTeamAnswer`), igual que con la respuesta a una pregunta.
 */
final class DecideApproval
{
    /** Por qué no, en una o dos frases. */
    public const WHY_MAX = 300;

    /** Si se intentó y no se pudo, cuánto más espera a que alguien decida. */
    private const RETRY_MINUTES = 5;

    public function __construct(
        private readonly ActionHealth $health,
        private readonly AiServiceMessage $messages,
        private readonly UpdateConversation $update,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $changes  lo que cambió la persona, por la clave de cada dato
     * @param  string|null  $seen  el último mensaje del cliente que tenía a la vista (`msg_…`)
     *
     * @throws TeamQuestionConflict si ya no espera que alguien decida
     * @throws ApprovalProblem si no se hizo, con qué pasó
     */
    public function allow(TeamQuestion $question, string $userId, array $changes = [], ?string $seen = null): TeamQuestion
    {
        $question->refresh();
        if (self::decidedBy($question, $userId, 'allowed')) {
            return $question;
        }
        $c = Conversation::query()->findOrFail($question->conversation_id);
        [$wrote, $said] = self::wroteAfter($question);
        if ($wrote !== null && $wrote->publicId() !== $seen) {
            throw ApprovalProblem::wrote($wrote, $said);
        }
        [$action, $runner, $cannot] = ProposedAction::now((array) $question->proposal, $question->workspace_id);
        if ($action === null || $runner === null) {
            throw ApprovalProblem::cannot((string) $cannot);
        }
        $asked = (array) $question->proposal;
        [$call, $proposal] = $this->prepared($question, $changes, $action, $runner, $c);

        $run = DB::transaction(function () use ($question, $userId, $call, $proposal, $c): ?AgentActionRun {
            $row = TeamQuestion::query()->whereKey($question->id)->lockForUpdate()->firstOrFail();
            if (self::decidedBy($row, $userId, 'allowed')) {
                return null;
            }
            $run = $this->record($call->action, $c, $row, $userId, 'confirmed', $call->values, ['confirmed_at' => now()]);
            $row->forceFill(['status' => 'answered', 'outcome' => 'doing', 'answered_by' => $userId, 'answered_at' => now(), 'run_id' => $run->id, 'proposal' => $proposal])->save();

            return $run;
        });
        if ($run === null) {
            return $question->refresh();
        }
        TeamQuestions::updated($c); // que nadie más lo intente mientras se hace

        return $this->finish($question->refresh(), $asked, $run, $call, $runner, ActionTools::run($runner, $call->withRun($run->id)), $userId);
    }

    /**
     * @param  string|null  $why  el motivo, si lo dio: la IA lo dice con sus palabras
     *
     * @throws TeamQuestionConflict si ya no espera que alguien decida
     */
    public function deny(TeamQuestion $question, string $userId, ?string $why = null): TeamQuestion
    {
        $why = mb_substr(trim((string) preg_replace('/[\x00-\x1F\s]+/u', ' ', (string) $why)), 0, self::WHY_MAX);
        $c = Conversation::query()->findOrFail($question->conversation_id);
        $run = DB::transaction(function () use ($question, $userId, $why, $c): ?AgentActionRun {
            $row = TeamQuestion::query()->whereKey($question->id)->lockForUpdate()->firstOrFail();
            if (self::decidedBy($row, $userId, 'denied')) {
                return null;
            }
            $proposal = (array) $row->proposal;
            $action = AgentAction::query()->withTrashed()->where('workspace_id', $row->workspace_id)->whereKey((string) ($proposal['action'] ?? ''))->first()
                ?? (new AgentAction)->forceFill(['key' => (string) ($proposal['key'] ?? ''), 'name' => (string) ($proposal['name'] ?? ''), 'kind' => (string) ($proposal['kind'] ?? 'write')]);
            $run = $this->record($action, $c, $row, $userId, 'declined', (array) ($proposal['values'] ?? []));
            $row->forceFill(['status' => 'answered', 'outcome' => null, 'answered_by' => $userId, 'answered_at' => now(), 'run_id' => $run->id,
                'answer' => $why !== '' ? __('No: :why', ['why' => $why]) : __('No'), 'proposal' => ['decision' => 'denied', 'why' => $why !== '' ? $why : null, 'problem' => null] + $proposal])->save();

            return $run;
        });
        $question->refresh();
        if ($run === null) {
            return $question;
        }
        ConversationEvent::record($run->workspace_id, $c->id, 'action', $userId, AgentActionRun::eventData($run));
        $this->audit->handle('agent.approval_denied', null, ['what' => $run->action_name, 'question' => $question->publicId()], $question->workspace_id, null, $userId);

        return $this->tell($question, $c, $userId);
    }

    /** ¿Esa persona ya lo había decidido igual? Dos toques en el botón, o la app que reintenta sin señal, no son otra decisión. */
    private static function decidedBy(TeamQuestion $q, string $userId, string $decision): bool
    {
        if ($q->status === 'answered' && $q->answered_by === $userId && $q->decision() === $decision) {
            return true;
        }
        if ($q->status !== 'pending' || ! $q->isApproval()) {
            throw new TeamQuestionConflict($q);
        }

        return false;
    }

    /**
     * Lo último que escribió el cliente después de que la IA pidió permiso, con su texto.
     *
     * @return array{0: Message|null, 1: string}
     */
    public static function wroteAfter(TeamQuestion $q): array
    {
        $last = Message::query()->where('conversation_id', $q->conversation_id)->where('direction', 'in')->where('id', '>', $q->id)->orderByDesc('id')->first();

        return $last === null ? [null, ''] : [$last, mb_strimwidth(trim((string) preg_replace('/\s+/u', ' ', SharedContent::describe((array) $last->payload))), 0, 200, '…')];
    }

    /**
     * La acción lista para hacerse y la propuesta como queda guardada: los datos que se vieron o, con cambios, los nuevos con el antes y
     * el después.
     *
     * @param  array<string, mixed>  $changes
     * @return array{0: ActionCall, 1: array<string, mixed>}
     */
    private function prepared(TeamQuestion $question, array $changes, AgentAction $action, ActionRunner $runner, Conversation $c): array
    {
        $proposal = (array) $question->proposal;
        $values = (array) ($proposal['values'] ?? []);
        /** @var list<array{key: string, label: string, type: string, options: list<string>, value: mixed, text: string, required: bool, editable: bool}> $fields lo guardó `ProposedAction::from` */
        $fields = array_values((array) ($proposal['fields'] ?? []));
        $editable = array_column(array_filter($fields, fn (array $f): bool => $f['editable']), 'label', 'key');
        foreach (array_keys($changes) as $key) {
            if (! array_key_exists($key, $editable)) {
                throw ApprovalProblem::invalid(__('Ese dato no se puede cambiar aquí.'), (string) $key);
            }
        }
        $contact = $c->contact_id !== null ? Contact::query()->find($c->contact_id) : null;
        if ($changes !== []) {
            [$values, $problem] = $runner->values($action, [...$values, ...$changes]);
            if ($problem !== null) {
                throw ApprovalProblem::invalid($problem['message'], $problem['field']);
            }
        }
        $call = ActionCall::for($action, $values, $contact, $c);
        if (($refused = $runner->refuses($call)) !== null) {
            $why = (string) ActionOutcome::errorText($refused);
            throw $changes !== [] ? ApprovalProblem::invalid($why, count($changes) === 1 ? (string) array_key_first($changes) : null) : ApprovalProblem::cannot($why);
        }
        $after = ProposedAction::fields($call, $runner);
        $changed = $changes !== [] ? ProposedAction::changed($fields, $after) : [];
        $final = $changed !== [] ? ['values' => $values, 'fields' => $after, 'changed' => $changed, 'final' => ProposedAction::words(['fields' => $after] + $proposal)] : [];

        return [$call, ['decision' => 'allowed', 'problem' => null] + $final + $proposal];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $extra
     */
    private function record(AgentAction $action, Conversation $c, TeamQuestion $q, string $userId, string $status, array $values, array $extra = []): AgentActionRun
    {
        if ($action->exists && $status === 'confirmed') {
            AgentAction::query()->whereKey($action->id)->toBase()->increment('uses_count', 1, ['last_used_at' => now()]);
        }

        return AgentActionRun::query()->create([
            'workspace_id' => $c->workspace_id, 'action_id' => $action->exists ? $action->id : null, 'action_key' => $action->key, 'action_name' => $action->name, 'kind' => $action->kind,
            'conversation_id' => $c->id, 'contact_id' => $c->contact_id, 'turn_id' => $q->turn_id, 'status' => $status, 'input' => $values, 'decided_by' => $userId, 'is_test' => false,
        ] + $extra);
    }

    /**
     * Cómo quedó: hecho, sin hacer (se puede intentar otra vez) o sin saber.
     *
     * @param  array<string, mixed>  $asked  la propuesta como la pidió la IA: si no se hizo, vuelve a esperar con sus datos
     */
    private function finish(TeamQuestion $question, array $asked, AgentActionRun $run, ActionCall $call, ActionRunner $runner, ActionOutcome $outcome, string $userId): TeamQuestion
    {
        $c = Conversation::query()->findOrFail($question->conversation_id);
        $proposal = (array) $question->proposal;
        $why = $outcome->ok ? '' : ($outcome->why ?? (string) ActionOutcome::errorText($outcome->error));
        $retry = ! $outcome->ok && self::nothingDone($call, $outcome);
        DB::transaction(function () use ($question, $asked, $run, $call, $outcome, $proposal, $why, $retry, $c): void {
            $run->forceFill(['status' => $outcome->ok ? 'succeeded' : 'failed'] + ActionTools::result($outcome))->save();
            $question->forceFill(match (true) {
                $outcome->ok => ['outcome' => null, 'answer' => self::doneText($call, $outcome), 'proposal' => ['result' => self::kept($outcome)] + $proposal],
                // Vuelve a esperar, salvo que mientras tanto el chat se cerrara o lo tomara alguien.
                $retry => ['status' => match (true) {
                    $c->status === 'closed' || $c->isBlocked() => 'canceled', $c->ai_mode !== 'auto' => 'taken', default => 'pending',
                }, 'outcome' => null, 'answered_by' => null, 'answered_at' => null, 'run_id' => null, 'proposal' => ['problem' => $why] + $asked,
                    'due_at' => $question->due_at?->greaterThan(now()->addMinutes(self::RETRY_MINUTES)) === true ? $question->due_at : now()->addMinutes(self::RETRY_MINUTES)],
                default => ['outcome' => 'closed', 'answer' => __('No supimos si quedó hecho.'), 'proposal' => ['unsure' => true] + $proposal],
            })->save();
        });
        ConversationEvent::record($run->workspace_id, $c->id, 'action', $userId, AgentActionRun::eventData($run));
        if ($call->action->exists) {
            $this->health->record($call->action, $outcome);
        }
        if ($outcome->ok) {
            $changed = array_column((array) ($proposal['changed'] ?? []), 'label');
            $this->audit->handle('agent.approval_allowed', $call->action->exists ? $call->action : null, ['what' => $run->action_name, 'question' => $question->publicId()] + ($changed !== [] ? ['changed' => $changed] : []),
                $question->workspace_id, null, $userId);

            return $this->tell($question, $c, $userId);
        }
        if ($retry) {
            if ($question->status === 'taken') {
                TeamQuestions::waits($c, $question->created_at);
            }
            TeamQuestions::updated($c);
            throw ApprovalProblem::failed($why);
        }
        TeamQuestions::record($question, 'team_answered', $userId);
        self::unsure($c, $run, $runner->system($call->action), $this->messages, $this->update);
        TeamQuestions::updated($c);
        throw ApprovalProblem::unsure($runner->system($call->action));
    }

    /**
     * No se sabe si quedó hecho lo que alguien autorizó: el cliente se entera y el chat pasa primero a quien lo autorizó. También desde
     * `igr:agent:actions-expire`, si el proceso se cortó.
     */
    public static function unsure(Conversation $c, AgentActionRun $run, string $system, AiServiceMessage $messages, UpdateConversation $update): void
    {
        if (TellTeamAnswer::blocked($c) === null) {
            $messages->send($c, __('No pude comprobar si quedó hecho; una persona del equipo lo revisa y te escribe.'), 'agent:act:stuck:'.$run->id);
        }
        $update->handoff($c, 'action_failed', 'ai', __('Se autorizó «:action» y no supimos si quedó hecho. Revísalo en :system antes de repetirlo: pudo haber llegado.', ['action' => $run->action_name, 'system' => $system]),
            $run->decided_by !== null ? [$run->decided_by] : []);
    }

    /** La IA vuelve al chat con lo que se decidió; si ahora no puede, queda listo para que lo diga una persona. */
    private function tell(TeamQuestion $question, Conversation $c, string $userId): TeamQuestion
    {
        TeamQuestions::record($question, 'team_answered', $userId);
        $why = TellTeamAnswer::blocked($c);
        $why !== null ? TellTeamAnswer::leave($c, $why) : TellTeamAnswer::dispatch($question->workspace_id, $question->id);
        TeamQuestions::updated($c);

        return $question->refresh();
    }

    /** ¿Es seguro que no cambió nada? El sistema contestó que no, o ni siquiera se llamó. Lo que solo consulta se puede repetir siempre. */
    private static function nothingDone(ActionCall $call, ActionOutcome $outcome): bool
    {
        return $call->action->kind === 'read' || in_array($outcome->error, ['unsafe_url', 'auth', 'gone', 'changed', 'busy', 'refused'], true)
            || ($outcome->error === 'http_4xx' && $outcome->httpStatus !== 408);
    }

    /** Cómo quedó, para la IA, para la historia y, si le toca a una persona, para enviárselo al cliente tal cual. */
    private static function doneText(ActionCall $call, ActionOutcome $outcome): string
    {
        $done = ActionTemplate::done($call->action->done_template, $call->vars, $outcome->values);
        $read = array_filter(array_map(fn (string $line): string => UntrustedText::line($line, 200), ActionTemplate::listed($outcome->values)), fn (string $l) => $l !== '');
        $link = $outcome->left['link'] ?? '';
        $text = match (true) {
            isset($outcome->left['say']) => str_contains($outcome->left['say'], $link) ? $outcome->left['say'] : $outcome->left['say']."\n".$link,
            $done !== '' => UntrustedText::clean($done),
            $call->action->kind === 'read' && $read !== [] => implode("\n", $read),
            default => implode("\n", [TeamQuestions::done(), ...$read]),
        };

        return mb_substr($text, 0, TeamQuestion::ANSWER_MAX);
    }

    /**
     * Lo que se guarda del resultado: sus valores y, si dejó un enlace, cuál y a qué cobro o carrito corresponde.
     *
     * @return array<string, mixed>
     */
    private static function kept(ActionOutcome $outcome): array
    {
        return ['values' => AgentActionRun::clip($outcome->values)] + array_intersect_key($outcome->left, ['link' => true, 'cart' => true, 'charge' => true]);
    }
}
