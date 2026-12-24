<?php

declare(strict_types=1);

namespace App\Domain\Flows\Engine\Handlers;

use App\Domain\Flows\Engine\NodeHandler;
use App\Domain\Flows\Engine\Outcome;
use App\Domain\Flows\Engine\RunState;
use App\Domain\Flows\Graph\ChatStepRules;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Support\RunChat;
use App\Domain\Flows\Support\RunLead;
use App\Domain\Flows\Support\StepChat;
use App\Domain\Flows\Watches\WatchedRun;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Support\ChatActor;
use App\Domain\Inbox\Support\RuleMoves;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Services\Leads\Actions\AssignLead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadSettings;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use InvalidArgumentException;

/**
 * «Asignar a una persona» (M09): el chat de la automatización (`RunChat`: el que la hizo empezar o el más reciente del contacto) en la
 * bandeja y su lead abierto (`RunLead`) quedan con la persona elegida o, en modo automático,
 * con las reglas de la bandeja (turnos entre quien está disponible) y las de leads
 * (turnos o por servicio), solo si todavía no tenían a nadie. Sin conversación ni
 * lead sigue por «falló». El grupo de control y las pruebas no cambian nada.
 *
 * Si la persona elegida está fuera de «Disponible» (0.88.0, `AssignConversation::toPerson`), el chat lo toma quien sí está; el
 * lead sí queda a su nombre: es suyo, no algo que un cliente espera ahora.
 *
 * También a un equipo (`team`) o a otra persona disponible (`other`: el que lo tiene y no contesta no se queda con él), solo el chat (0.93.0).
 * Una automatización no le quita un chat a quien lo tomó mientras tanto (`StepChat`) ni lo pasa más de tres veces en el día (`RuleMoves`):
 * lo dice en el recorrido y sigue.
 */
final class AssignAgentHandler implements NodeHandler
{
    public function __construct(private readonly AssignConversation $conversations, private readonly AssignLead $leads) {}

    public function handle(RunState $state, array $node): Outcome
    {
        if ($state->isHoldout()) {
            return Outcome::next(record: 'skipped_holdout');
        }
        if ($state->isTest()) {
            return Outcome::next(details: ['test' => true]);
        }
        $c = $node['config'];
        $mode = (string) ($c['mode'] ?? 'auto');
        if (in_array($mode, ['team', 'other'], true)) {
            return $this->pass($state, $mode === 'team' ? ChatStepRules::team($c['team_id'] ?? null, $state->workspace->id) : null, $mode === 'team');
        }
        $userId = $mode === 'user' ? PrefixedId::decode(User::ID_PREFIX, (string) ($c['user_id'] ?? '')) : null;
        if ($mode === 'user' && ($userId === null || ! $state->workspace->users()->where('users.id', $userId)->exists())) {
            return Outcome::next('failed', 'failed', ['reason' => 'not_a_member'], fallback: true);
        }
        $conversation = RunChat::of($state->run);
        $lead = RunLead::of($state->run);
        if ($conversation === null && $lead === null) {
            return Outcome::next('failed', 'failed', ['reason' => 'nothing_to_assign'], fallback: true);
        }
        $details = [];
        if ($conversation !== null) {
            try {
                $details = $this->chat($state, $conversation, fn (Conversation $chat, string $actor): ?string => $userId !== null
                    ? $this->conversations->toPerson($chat, $userId, $actor) : $this->conversations->auto($chat, actor: $actor));
            } catch (InvalidArgumentException) {
                $details = ['conversation_skipped' => 'not_inbox_agent'];
            }
        }
        if ($lead !== null) {
            $owner = $userId ?? $lead->owner_id ?? $this->leads->handle($lead, LeadSettings::for($state->workspace->id));
            if ($owner !== null && $owner !== $lead->owner_id) {
                $name = User::query()->whereKey($owner)->value('name');
                LeadActivity::log($lead, 'owner', 'system', ['from' => $lead->owner_id !== null ? 'usr_'.$lead->owner_id : null, 'to' => 'usr_'.$owner, 'to_name' => $name, 'flow' => $state->flow->publicId()]);
                $lead->forceFill(['owner_id' => $owner])->save();
            }
            $details['lead'] = $lead->publicId();
            $details['owner'] = $owner !== null ? 'usr_'.$owner : null;
        }

        return Outcome::next(record: isset($details['reason']) && $lead === null ? 'skipped' : 'continue', details: $details);
    }

    /** El chat a un equipo, o a otra persona que esté disponible (0.93.0). El lead sigue con quien lo lleva. */
    private function pass(RunState $state, ?string $teamId, bool $toTeam): Outcome
    {
        $chat = RunChat::of($state->run);
        $team = $teamId !== null ? InboxTeam::query()->find($teamId) : null;
        if ($chat === null || ($toTeam && $team === null)) {
            return Outcome::next(record: 'skipped', details: ['reason' => $chat === null ? 'no_chat' : 'team_gone']);
        }
        [$owner, $queue] = [$chat->assignee_id, $chat->team_id];
        $details = $this->chat($state, $chat, function (Conversation $c, string $actor) use ($state, $team): ?string {
            if ($team === null) {
                return $this->conversations->toSomeoneElse($c, 'flow', $actor);
            }
            $had = $c->assignee_id;
            $to = $this->conversations->toTeam($c, $team, $actor);

            // Quien lo tiene es de ese equipo y justo no ha contestado: lo toma otra persona del equipo que esté.
            return $had !== null && $to === $had && (($state->run->context ?? [])['watch']['moment'] ?? null) === 'chat_unanswered'
                ? $this->conversations->toSomeoneElse($c, 'flow', $actor) ?? $to : $to;
        });
        if (! isset($details['reason']) && $chat->assignee_id === $owner && $chat->team_id === $queue) {
            $details = ['reason' => $toTeam ? 'same' : 'nobody_else'];
        }

        return Outcome::next(record: isset($details['reason']) ? 'skipped' : 'continue', details: $details + ($team !== null && ! isset($details['reason']) ? ['team' => $team->publicId()] : []));
    }

    /**
     * El chat cambia de manos, si se puede: `StepChat` dice si alguien ya se encarga (en las que esperan a que algo no pase) y `RuleMoves`, si
     * hoy ya lo pasaron las veces que son.
     *
     * @param  callable(Conversation, string): ?string  $move
     * @return array<string, mixed> `conversation`: a quién quedó; o `reason`: por qué no
     */
    private function chat(RunState $state, Conversation $chat, callable $move): array
    {
        $why = WatchedRun::thing($state->run) !== null ? StepChat::why($state->run, $chat, NodeTypes::ASSIGN_AGENT) : ($chat->isBlocked() ? ['reason' => 'blocked'] : null);
        if ($why !== null) {
            return $why;
        }
        $actor = ChatActor::flow($state->flow->id);
        [$tried, $to] = RuleMoves::run($chat, $actor, fn (Conversation $c): ?string => $move($c, $actor));

        return $tried ? ['conversation' => $to] : ['reason' => 'moves_limit'];
    }
}
