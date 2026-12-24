<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Premium;

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Outcomes\ChatOutcome;
use App\Domain\Inbox\Support\ChatInstructions;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * «Deshacer» en lugar de confirmar (0.19.0, competencia-experiencia.md §3 #29): cerrar, asignar y devolver a la IA se
 * hacen en el momento y el aviso ofrece deshacer durante 5 segundos. Deshacer vuelve al valor de antes **solo si el chat
 * sigue como lo dejó esa acción** (`expect`): si otra persona ya lo cambió, no pisa su cambio (`UndoConflict`, 409).
 * Deshacer un cierre también devuelve las instrucciones para la IA que el cierre quitó (0.20.0), lo que la IA le había preguntado
 * al equipo (0.87.0) y cómo había terminado antes (0.88.0); deshacer un «Reabrir» lo deja cerrado con el resultado que tenía.
 *
 * La revisión y el cambio van en una transacción con el chat bloqueado (`lockForUpdate`), así dos «Deshacer» o un
 * «Deshacer» y otro cambio al mismo tiempo no se cruzan.
 */
final class UndoInboxAction
{
    public const KINDS = ['status', 'assignee', 'ai_mode'];

    public function __construct(private readonly UpdateConversation $update, private readonly AssignConversation $assign) {}

    /**
     * @param  string  $kind  `status`, `assignee` o `ai_mode` (`KINDS`)
     * @param  string|null  $expect  el valor que dejó la acción (para `assignee`, el id público de la persona o null)
     * @param  string|null  $restore  el valor de antes
     *
     * @throws UndoConflict si el chat ya no está como lo dejó la acción
     * @throws InvalidArgumentException si el valor de antes no es válido
     */
    public function handle(Conversation $conversation, string $kind, ?string $expect, ?string $restore, string $actor): Conversation
    {
        return DB::transaction(function () use ($conversation, $kind, $expect, $restore, $actor): Conversation {
            /** @var Conversation $c */
            $c = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            match ($kind) {
                'status' => $this->status($c, $expect, $restore, $actor),
                'assignee' => $this->assignee($c, $expect, $restore, $actor),
                'ai_mode' => $this->aiMode($c, $expect, $restore, $actor),
                default => throw new InvalidArgumentException(__('No se puede deshacer esa acción.')),
            };

            return $c;
        });
    }

    private function status(Conversation $c, ?string $expect, ?string $restore, string $actor): void
    {
        if ($c->status !== $expect) {
            throw new UndoConflict;
        }
        if ($restore === null || ! in_array($restore, UpdateConversation::STATUSES, true)) {
            throw new InvalidArgumentException(__('Estado no válido.'));
        }
        // Deshacer un cierre devuelve las instrucciones para la IA que ese cierre quitó (el último cambio de estado es él).
        [$cleared, $questions] = [[], null];
        if ($expect === 'closed' && $restore !== 'closed') {
            $close = ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', 'status')->orderByDesc('id')->first();
            $ids = $close !== null && ($close->data['to'] ?? null) === 'closed' ? ($close->data['ai_notes_cleared'] ?? []) : [];
            $cleared = is_array($ids) ? $ids : [];
            $questions = $close !== null && ($close->data['to'] ?? null) === 'closed' ? ($close->data['questions_closed'] ?? null) : null;
            if ($close !== null && ($close->data['to'] ?? null) === 'closed') {
                ChatOutcome::restore($c, (array) $close->data);
            }
        }
        $this->update->status($c, $restore, $actor, $restore === 'closed' ? [ChatOutcome::UNDO => '1'] : []);
        ChatInstructions::restore($c, $cleared);
        TeamQuestions::reopen($c, $questions);
    }

    private function assignee(Conversation $c, ?string $expect, ?string $restore, string $actor): void
    {
        $expected = $expect !== null ? PrefixedId::decode(User::ID_PREFIX, $expect) : null;
        if ($c->assignee_id !== $expected) {
            throw new UndoConflict;
        }
        $previous = $restore !== null ? PrefixedId::decode(User::ID_PREFIX, $restore) : null;
        if ($restore !== null && $previous === null) {
            throw new InvalidArgumentException(__('Esa persona no atiende la bandeja de este espacio de trabajo.'));
        }
        // Un agente solo puede soltar el chat o quedárselo; devolverlo a otra persona es de quien ve todo.
        if ($previous !== null && $previous !== $actor && ! InboxAccess::seesAll()) {
            abort(403);
        }
        $this->assign->assign($c, $previous, $actor);
    }

    private function aiMode(Conversation $c, ?string $expect, ?string $restore, string $actor): void
    {
        if ($c->ai_mode !== $expect) {
            throw new UndoConflict;
        }
        if ($restore === null || ! in_array($restore, UpdateConversation::AI_MODES, true)) {
            throw new InvalidArgumentException(__('Modo de IA no válido.'));
        }
        $this->update->aiMode($c, $restore, $actor);
    }
}
