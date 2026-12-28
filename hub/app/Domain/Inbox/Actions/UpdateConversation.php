<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Jobs\MarkInboundSeen;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Jobs\SendChatRating;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Outcomes\ChatOutcome;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatActor;
use App\Domain\Inbox\Support\ChatInstructions;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\ChatTaken;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Inbox\Support\NoteMentions;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Inbox\Tasks\ChatTasks;
use App\Domain\Inbox\Tasks\EndChatTask;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Segments\Support\SegmentSignals;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TeamMembership;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Cambios de una conversación desde la bandeja, cada uno con su evento:
 * estado (al cerrar se mide la resolución del ciclo), etiquetas, modo de IA,
 * traspaso a un humano, leído y notas internas.
 *
 * La IA en el chat (0.8.0, `AgentAttention`): lo que elige una persona queda fijo en ese chat (`ai_hold = person`);
 * cuando alguien del equipo escribe o toma el chat, la IA se pausa (`team`) y vuelve sola tras las horas sin mensajes
 * del equipo de los ajustes del agente; cuando la IA lo pasa a una persona (`handoff`), deja el motivo y un resumen,
 * se asigna y se avisa al equipo.
 *
 * Una acción en curso (0.79.0, `ChatTask`) termina aquí antes de cualquiera de esos cambios, y al cerrar el chat: por aquí
 * pasan los mensajes del panel, los de la app del celular y las llamadas.
 */
final class UpdateConversation
{
    public const STATUSES = ['open', 'pending', 'closed'];

    public const AI_MODES = ['off', 'assist', 'auto'];

    public function __construct(private readonly AssignConversation $assign, private readonly EndChatTask $endTask) {}

    /**
     * @param  array<string, string>  $extra  lo que va además en el evento (0.24.0: `reason`, por qué lo cerró la IA; 0.88.0: `until`, hasta cuándo se pospuso)
     * @param  string|null  $outcome  al cerrar (0.88.0), cómo terminó: una clave de `Outcomes\CloseOutcomes`, o null si no se dijo. Lo que elige una
     *                                persona se revisa antes con `CloseOutcomes::pick` (o `ChatOutcome::chosen`). Un chat que ya estaba cerrado se queda
     *                                como estaba, también con su resultado: cerrar varios a la vez no pisa el de nadie
     * @param  bool  $survey  «¿Cómo te atendimos?» al cerrar, si aplica: no cuando se cierran varios a la vez (0.88.0, `BulkChats`)
     */
    public function status(Conversation $c, string $status, string $actor, array $extra = [], ?string $outcome = null, bool $survey = true): Conversation
    {
        if (! in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException(__('Estado no válido.'));
        }
        if ($c->status === $status) {
            return $c;
        }
        if ($status === 'closed') {
            HeldSends::flush($c, $actor, everyone: true); // lo último que se escribió sale antes de cerrar (0.88.0)
            if ($c->status === $status) {
                return $c; // eso mismo lo cerró: iba con una respuesta rápida que cierra el chat
            }
        }
        $data = ['from' => $c->status, 'to' => $status] + array_filter($extra, fn ($v) => $v !== '');
        if ($status === 'closed') {
            $this->endTask->inChat($c, 'chat_closed', $actor);
            // Las instrucciones para la IA valen hasta que se cierra el chat (0.16.0); «Deshacer» las devuelve (0.20.0).
            $cleared = ChatInstructions::clearOnClose($c);
            if ($cleared !== []) {
                $data['ai_notes_cleared'] = $cleared;
            }
            // Lo que la IA le preguntó al equipo (0.87.0) ya no se espera; «Deshacer» también lo devuelve.
            $questions = TeamQuestions::chatClosed($c);
            if ($questions !== []) {
                $data['questions_closed'] = $questions;
            }
            if (! $survey) {
                $data['survey'] = false; // varios a la vez (0.88.0): el chat de la web tampoco le pregunta (`ChatRating::unasked`)
            }
            // Con `resolved_at`, el ciclo de `opened_at` ya se había cerrado y nadie empezó otro (un comentario respondido por
            // privado, un chat de antes de la 0.76.0): el tiempo sería el del ciclo viejo, así que no se mide.
            $opened = $c->resolved_at === null ? $c->opened_at : null;
            // Varios agentes (0.23.0): el último traspaso entre agentes se borra con el ciclo y el siguiente vuelve a decidir.
            $c->forceFill(['resolved_at' => now(), 'unread_count' => 0, 'awaiting_since' => null, 'ai_transfer' => null, 'ai_routed_at' => null]);
            if ($opened !== null) {
                $data['resolution_seconds'] = (int) now()->diffInSeconds($opened, true);
            }
            $data += ChatOutcome::close($c, $outcome, $actor, $extra);
        }
        if ($c->status === 'closed') {
            $c->forceFill(['opened_at' => now(), 'resolved_at' => null, 'first_response_seconds' => null, 'ai_routed_at' => null]);
        }
        // Cómo terminó (0.88.0) también cambia al deshacer un cierre: los grupos «Cómo terminó su último chat» se revisan.
        $ended = $c->isDirty(['outcome', 'outcome_at']);
        $c->forceFill(['status' => $status, 'pending_since' => $status === 'pending' ? now() : null])->save();
        ConversationEvent::record($c->workspace_id, $c->id, 'status', $actor, $data);
        event(new InboxUpdated($c->workspace_id, $c->publicId(), 'status', $c->assignee_id));
        if ($ended) {
            SegmentSignals::chatChanged($c->workspace_id, $c->contact_id);
        }
        if ($status === 'closed' && $survey && ! $c->isBlocked()) {
            // «¿Cómo te atendimos?» (0.47.0): sale un minuto después si aplica; «Deshacer» la frena.
            SendChatRating::afterClose($c, $actor);
        }

        return $c;
    }

    /**
     * Corregir cómo terminó un chat que ya está cerrado (0.88.0), sin reabrirlo: conserva cuándo y quién lo cerró, y deja su línea en la
     * historia. Uno cerrado antes de la 0.88.0 toma la fecha de su cierre.
     */
    public function outcome(Conversation $c, ?string $outcome, string $actor): Conversation
    {
        if ($c->status !== 'closed' || $c->outcome === $outcome) {
            return $c;
        }
        $c->forceFill(['outcome' => $outcome] + ($c->outcome_at === null ? ['outcome_at' => $c->resolved_at ?? now(), 'outcome_by' => ChatActor::stored($actor)] : []))->save();
        ConversationEvent::record($c->workspace_id, $c->id, 'outcome', $actor, ChatOutcome::named($outcome));
        event(new InboxUpdated($c->workspace_id, $c->publicId(), 'status', $c->assignee_id));
        SegmentSignals::chatChanged($c->workspace_id, $c->contact_id);

        return $c;
    }

    /** @param list<string> $labels */
    public function labels(Conversation $c, array $labels, string $actor): Conversation
    {
        $clean = self::cleanLabels($labels);
        $before = array_values((array) $c->labels);
        $c->forceFill(['labels' => $clean])->save();

        return $this->labelsChanged($c, $before, $clean, $actor);
    }

    /**
     * Poner y quitar etiquetas sobre las que el chat tiene ahora (0.81.0): si otra persona, o la IA, cambió las suyas
     * mientras tanto, no se pierden.
     *
     * @param  list<string>  $add
     * @param  list<string>  $remove
     */
    public function changeLabels(Conversation $c, array $add, array $remove, string $actor): Conversation
    {
        [$before, $after] = DB::transaction(function () use ($c, $add, $remove): array {
            $before = array_values((array) Conversation::query()->whereKey($c->id)->lockForUpdate()->firstOrFail()->labels);
            $after = self::cleanLabels([...array_values(array_diff($before, $remove)), ...$add]);
            $c->forceFill(['labels' => $after]);
            $c->newQuery()->whereKey($c->id)->update(['labels' => json_encode($after, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
            $c->syncOriginalAttribute('labels');

            return [$before, $after];
        });

        return $before === $after ? $c : $this->labelsChanged($c, $before, $after, $actor);
    }

    /**
     * @param  array<array-key, mixed>  $labels
     * @return list<string>
     */
    private static function cleanLabels(array $labels): array
    {
        $clean = array_values(array_unique(array_filter(array_map(fn ($l) => mb_substr(trim((string) $l), 0, 32), $labels), fn ($l) => $l !== '')));
        if (count($clean) > 10) {
            throw new InvalidArgumentException(__('Máximo 10 etiquetas por conversación.'));
        }

        return $clean;
    }

    /**
     * @param  list<string>  $before
     * @param  list<string>  $clean
     */
    private function labelsChanged(Conversation $c, array $before, array $clean, string $actor): Conversation
    {
        ConversationEvent::record($c->workspace_id, $c->id, 'label', $actor, ['added' => array_values(array_diff($clean, $before)), 'removed' => array_values(array_diff($before, $clean))]);
        event(new InboxUpdated($c->workspace_id, $c->publicId(), 'label', $c->assignee_id));
        SegmentSignals::chatChanged($c->workspace_id, $c->contact_id);

        return $c;
    }

    /**
     * Una persona elige qué hace la IA en este chat. Si coincide con lo que dicen los ajustes del agente, el chat vuelve
     * a seguirlos; si no, queda fijo. Al dárselo a la IA con el último mensaje sin responder, la IA lo atiende ya.
     */
    public function aiMode(Conversation $c, string $mode, string $actor): Conversation
    {
        if (! in_array($mode, self::AI_MODES, true)) {
            throw new InvalidArgumentException(__('Modo de IA no válido.'));
        }
        HeldSends::flush($c, $actor, everyone: true); // si saliera después, volvería a pausar la IA (0.88.0)
        $this->endTask->inChat($c, 'team_stopped', $actor);
        $settings = AgentSettings::current($c->workspace_id);
        $follows = $mode === AgentAttention::settingsMode($settings, $c, Contact::query()->find($c->contact_id));
        $hold = $follows ? null : 'person';
        if ($c->ai_mode === $mode && $c->ai_hold === $hold) {
            return $c;
        }
        if ($mode !== 'auto' && $c->ai_hold === 'handoff') {
            $c->awaiting_since = WaitingChats::clock($c); // sin ella, el cliente sigue esperando a la persona desde el traspaso (0.88.0)
        }
        $c->forceFill(['ai_mode' => $mode, 'ai_hold' => $hold, 'ai_resume_at' => null]);
        if ($mode !== 'off') {
            $c->forceFill(['handoff_reason' => null, 'handoff_summary' => null]);
        }
        $c->save();
        ConversationEvent::record($c->workspace_id, $c->id, 'ai_mode', $actor, ['mode' => $mode]);
        event(new InboxUpdated($c->workspace_id, $c->publicId(), 'ai_mode', $c->assignee_id));
        // Lo que la IA le preguntó al equipo (0.87.0): sin ella atendiendo no vuelve sola; al devolverle el chat, lo dice.
        $mode === 'auto' ? TeamQuestions::giveBack($c) : TeamQuestions::stop($c, 'canceled');
        if ($mode !== 'off' && $settings->enabled) {
            $last = Message::query()->where('conversation_id', $c->id)->asked()->orderByDesc('id')->first();
            if ($last !== null && ! RunConversationAgent::answered($c, $last)) {
                RunConversationAgent::dispatch($c->workspace_id, $c->id, $last->id)->delay(max(0, (int) config('igr-ai.agent.debounce_seconds', 5)));
            }
        }

        return $c;
    }

    /**
     * Pasa la conversación a una persona: apaga la IA en el chat, guarda el motivo (y el resumen que deja la IA, también
     * como nota) y, si no tiene dueño, la asigna. La llama el agente de IA (`actor = ai`) o un humano. Cuando la pasa la
     * IA, avisa a quien la atiende o, sin dueño, a quienes atienden la bandeja.
     */
    /**
     * @param  list<string>  $among  varios agentes (0.23.0): las personas entre las que asigna el agente que pasa el chat
     *                               (`handoff_assignees`); vacío = las reglas de la bandeja
     * @param  string|null  $agent  la clave del agente que lo pasa (0.23.0; va en el evento si no es el principal)
     * @param  bool  $keepAi  la IA lo pasó por una falla suya y sigue respondiendo mientras nadie del equipo escribe o toma
     *                        el chat (0.24.1, `SalesAgent::OWN_FAILURES`; también si la IA no estaba, 0.77.0): `ai_mode` no
     *                        cambia y el evento lleva `ai_keeps`
     * @param  bool  $notify  avisar al equipo; no, si quien llama manda un aviso que ya dice qué hacer (0.87.0, `HandOverOrderCheck`)
     * @param  CarbonInterface|null  $since  desde cuándo esperaba ya a una persona (0.88.0): lo que la IA le preguntó al equipo y nadie contestó
     */
    public function handoff(Conversation $c, string $reason, string $actor, ?string $summary = null, array $among = [], ?string $agent = null, bool $keepAi = false, bool $notify = true, ?CarbonInterface $since = null): Conversation
    {
        HeldSends::flush($c, $actor, everyone: true);
        $reason = mb_substr($reason, 0, 64);
        $summary = $summary !== null && trim($summary) !== '' ? mb_substr(trim($summary), 0, 600) : null;
        // El aviso del traspaso ya dice por qué: la acción termina sin otro.
        $ended = $this->endTask->inChat($c, 'team_stopped', $actor);
        // Desde cuándo espera a una persona (0.88.0): la despedida de la IA quita `awaiting_since`, y si ella sigue contestando lo vuelve
        // a quitar en cada respuesta. Un segundo traspaso sin que nadie del equipo haya escrito es la misma espera.
        $counting = WaitingChats::clock($c);
        $start = $counting ?? now();
        $c->forceFill(['ai_mode' => $keepAi ? $c->ai_mode : 'off', 'ai_hold' => 'handoff', 'ai_resume_at' => null, 'handoff_reason' => $reason, 'handoff_summary' => $summary,
            'status' => 'open', 'awaiting_since' => $c->awaiting_since ?? now(), 'person_since' => $since !== null && $since->lessThan($start) ? $since : $start])->save();
        ConversationEvent::record($c->workspace_id, $c->id, 'handoff', $actor, ['reason' => $reason] + ($agent !== null && $agent !== 'main' ? ['agent' => $agent] : [])
            + ($keepAi ? ['ai_keeps' => true] : []));
        if ($summary !== null) {
            ConversationNote::query()->create(['workspace_id' => $c->workspace_id, 'conversation_id' => $c->id, 'user_id' => $actor === 'ai' ? null : $actor, 'body' => $summary]);
        }
        if ($ended || $counting === null) {
            // Aquí empieza la espera de la persona: nadie la estaba contando (la IA se despidió, o corría una acción del chat).
            WatchResponseTime::schedule(Workspace::query()->findOrFail($c->workspace_id), $c, AgentSettings::current($c->workspace_id), now());
        }
        $this->assign->auto($c, $among);
        if (! $keepAi) {
            TeamQuestions::stop($c, 'taken');
        }
        event(new InboxUpdated($c->workspace_id, $c->publicId(), 'handoff', $c->assignee_id));
        if ($actor === 'ai' && $notify) {
            $this->notifyHandoff($c, $reason);
        }

        return $c;
    }

    /**
     * La IA volvió y respondió un chat que esperaba a alguien porque ella no estaba (0.77.0): deja de esperar. Solo si nadie
     * lo tomó mientras tanto (se revisa en la base, no en el modelo de quien llama).
     */
    public function aiBack(Conversation $c, string $reason): void
    {
        if ($c->ai_hold !== 'handoff' || $c->handoff_reason !== $reason || ! $this->release($c, $reason)) {
            return;
        }
        ConversationEvent::record($c->workspace_id, $c->id, 'ai_mode', 'ai', ['mode' => (string) $c->ai_mode, 'reason' => 'resumed']);
        event(new InboxUpdated($c->workspace_id, $c->publicId(), 'ai_mode', $c->assignee_id));
    }

    /**
     * Una persona contestó con «Que siga la IA» un chat que ella había pasado sin dejar de atender (0.88.0): ya no espera a nadie. Antes
     * seguía en «Necesitan a una persona» hasta que alguien lo cerraba.
     */
    public function answeredWithAi(Conversation $c): void
    {
        if ($c->ai_hold === 'handoff') {
            $this->release($c);
        }
    }

    /** La IA sigue y el chat deja de esperar a una persona. Se revisa en la base, no en el modelo de quien llama. */
    private function release(Conversation $c, ?string $reason = null): bool
    {
        // Una persona pudo haber puesto la IA a mano en este chat: el modo sigue fijo.
        $follows = AgentAttention::settingsMode(AgentSettings::current($c->workspace_id), $c, Contact::query()->find($c->contact_id)) === $c->ai_mode;
        $values = ['ai_hold' => $follows ? null : 'person', 'handoff_reason' => null, 'handoff_summary' => null];
        $query = Conversation::query()->whereKey($c->id)->where('ai_hold', 'handoff');
        if ($reason !== null) {
            $query->where('handoff_reason', $reason);
        }
        if ($query->update($values) === 0) {
            return false;
        }
        $c->forceFill($values)->syncOriginalAttributes(array_keys($values));

        return true;
    }

    /**
     * Alguien del equipo escribió en el chat (o lo tomó): si la IA lo atendía o lo había pasado, se pausa y vuelve sola
     * cuando pasen las horas sin mensajes del equipo de los ajustes del agente (o al cerrar el chat). `$force` pausa
     * aunque la IA no estuviera atendiendo («Tomar el chat»).
     */
    public function pauseForTeam(Conversation $c, string $actor, bool $force = false, ?CarbonInterface $at = null): Conversation
    {
        $this->endTaskByTeam($c, $actor, $force ? 'taken' : 'team_wrote', $at);
        // Lo que la IA le preguntó al equipo (0.87.0): quien toma el chat sin escribir recibe lo que falta decir.
        $force ? TeamQuestions::stop($c, 'taken', $at) : TeamQuestions::personWrote($c, before: $at);
        if (! $force && $c->ai_mode !== 'auto' && ! in_array($c->ai_hold, ['team', 'handoff'], true)) {
            return $c;
        }
        $hours = AgentSettings::current($c->workspace_id)->attentionRules()['resume_hours'];
        // Un mensaje del equipo que llega tarde (sincronización): la pausa se cuenta desde que se escribió y, si ya
        // habría terminado, no hay nada que pausar.
        $resume = $hours !== null ? CarbonImmutable::instance($at ?? now())->addHours($hours) : null;
        if (! $force && $resume !== null && $resume->isPast()) {
            return $c;
        }
        if ($c->ai_hold === 'team' && $c->ai_resume_at !== null && $resume !== null && $c->ai_resume_at->greaterThan($resume)) {
            $resume = CarbonImmutable::instance($c->ai_resume_at);
        }
        $wasOn = $c->ai_mode !== 'off';
        // Una respuesta que esperaba revisión (0.22.0) queda descartada: el equipo ya respondió por su cuenta.
        if ($c->ai_review_turn_id !== null) {
            AgentTurn::query()->whereKey($c->ai_review_turn_id)->where('approval_status', 'pending')
                ->update(['approval_status' => 'discarded', 'approved_by' => PrefixedId::isUlid($actor) ? $actor : null, 'approved_at' => now()]);
        }
        $c->forceFill(['ai_mode' => 'off', 'ai_hold' => 'team', 'ai_resume_at' => $resume, 'ai_review_turn_id' => null])->save();
        if ($wasOn) {
            ConversationEvent::record($c->workspace_id, $c->id, 'ai_mode', $actor, ['mode' => 'off', 'reason' => 'team']);
            event(new InboxUpdated($c->workspace_id, $c->publicId(), 'ai_mode', $c->assignee_id));
        }

        return $c;
    }

    /**
     * Alguien del equipo escribió, tomó el chat o contestó una llamada: la acción en curso se detiene (0.79.0). Un mensaje de
     * la app del celular que llega tarde y es de antes de iniciarla no la detiene.
     */
    public function endTaskByTeam(Conversation $c, string $actor, string $reason = 'team_wrote', ?CarbonInterface $at = null): void
    {
        $started = $at !== null && $c->ai_hold === 'task' ? ChatTasks::live($c->id)?->created_at : null;
        if ($started === null || $at->greaterThanOrEqualTo($started)) {
            $this->endTask->inChat($c, $reason, $actor);
        }
    }

    /**
     * «Tomar el chat»: queda asignado a quien lo toma y la IA se pausa mientras esa persona atiende. `$check` y `$seen`,
     * como en `AssignConversation::claim`.
     *
     * @throws ChatTaken
     */
    public function take(Conversation $c, string $userId, bool $check = false, ?string $seen = null): Conversation
    {
        $this->assign->claim($c, $userId, $check, $seen);
        // Tomarlo no es contestarle: si la IA lo pasó y le siguió haciendo compañía, el cliente espera desde el traspaso (0.88.0).
        if ($c->ai_hold === 'handoff') {
            $c->awaiting_since = WaitingChats::clock($c);
        }

        return $this->pauseForTeam($c, $userId, true);
    }

    /**
     * Aviso del traspaso de la IA: a quien tiene el chat o, sin dueño, a quienes escuchan todos los chats (InboxAlerts),
     * por los canales que eligió cada uno en «Mis avisos» → Chats (en la app, push, correo, WhatsApp).
     */
    private function notifyHandoff(Conversation $c, string $reason): void
    {
        $workspace = Workspace::query()->find($c->workspace_id);
        if ($workspace === null) {
            return;
        }
        $targets = InboxAlerts::targets($workspace, $c->assignee_id, $c->team_id);
        if ($targets === []) {
            return;
        }
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'conversation.handoff', group: 'conversations', title: __('La IA te pasó el chat de :name', ['name' => ChatPreview::name($c)]),
            body: mb_ucfirst(self::reasonLabel($reason)).'.', path: 'bandeja/'.$c->publicId(), dedupe: 'conversation:'.$c->id.':handoff:'.now()->timestamp,
            subjectType: 'conversation', subjectId: $c->id, userIds: array_values($targets), quoteChat: $c->id,
        ));
    }

    /** El motivo del traspaso en palabras (para el aviso al equipo). */
    public static function reasonLabel(string $reason): string
    {
        return match ($reason) {
            'asked_for_person' => __('el cliente pide hablar con alguien'),
            'upset' => __('el cliente está molesto o tiene un reclamo'),
            'ready_to_buy' => __('el cliente quiere comprar'),
            'booked' => __('el cliente agendó una cita'),
            'sensitive' => __('es un tema delicado'),
            'qualified_owner', 'qualified_seller' => __('el cliente ya está calificado'),
            'action_failed' => __('no se pudo completar un cambio que el cliente confirmó'),
            'review_timeout' => __('nadie revisó a tiempo una respuesta delicada'),
            'unverified_numbers' => __('la IA no pudo confirmar un precio o una cifra'),
            'ai_unavailable' => __('la IA no está respondiendo ahora'),
            'ai_failed' => __('la IA no pudo terminar su respuesta'),
            'mail_loop' => __('parece que del otro lado contesta un programa'),
            'bot_loop' => __('parece que del otro lado contesta otra IA o un bot'),
            'manipulation' => __('el cliente intentó varias veces darle órdenes a la IA'),
            'no_team_answer' => __('nadie contestó a tiempo lo que la IA le preguntó al equipo'),
            'answer_not_sent' => __('la respuesta del equipo está lista y falta enviársela'),
            'identity_answer' => __('ya comprobó quién es y falta contestarle'),
            'promise_pending' => __('la IA quedó de avisarle algo de su pedido'),
            default => __('necesita a una persona'),
        };
    }

    /**
     * El contador de «sin leer» es de todo el equipo: lo quita quien tiene el chat o, si no tiene dueño (o su dueño ya no está),
     * quien lo abra (0.78.0). Que otra persona lo mire no se lo quita a quien lo atiende.
     */
    public function markRead(Conversation $c, ?string $actor = null): Conversation
    {
        $someoneElses = $actor !== null && $c->assignee_id !== null && $c->assignee_id !== $actor && TeamMembership::has($c->workspace_id, $c->assignee_id);
        if ((int) $c->unread_count > 0 && ! $someoneElses) {
            $c->forceFill(['unread_count' => 0])->save();
            event(new InboxUpdated($c->workspace_id, $c->publicId(), 'read', $c->assignee_id));
            // El cliente ve que ya lo leyeron, si el negocio no lo apagó (0.80.0).
            MarkInboundSeen::dispatch($c->workspace_id, $c->id)->afterCommit();
        }

        return $c;
    }

    /** «Marcar como no leído» (0.78.0): el chat vuelve a «No leídos» para atenderlo después. */
    public function markUnread(Conversation $c): Conversation
    {
        if ((int) $c->unread_count === 0) {
            $c->forceFill(['unread_count' => 1])->save();
            event(new InboxUpdated($c->workspace_id, $c->publicId(), 'unread', $c->assignee_id));
        }

        return $c;
    }

    /**
     * Nota interna del chat. Con `forAi` (0.16.0) es una instrucción para la IA en este chat (`ChatInstructions`): hasta
     * 500 caracteres, vale hasta que la quiten o se cierre el chat. `$mentions` (0.88.0): a quiénes nombra con «@», tal como lo
     * leyó `NoteMentions`; para que además les avise, `MentionInNote`.
     *
     * @param  string  $userId  quién la escribe: una persona o una automatización (`ChatActor::flow`, 0.93.0)
     * @param  list<array{label: string, user?: string, team?: string}>  $mentions
     */
    public function note(Conversation $c, string $body, string $userId, bool $forAi = false, array $mentions = []): ConversationNote
    {
        $body = $forAi ? NoteMentions::withoutAt($c->workspace_id, trim($body)) : trim($body);
        if ($forAi && ($body === '' || mb_strlen($body) > ChatInstructions::MAX_CHARS)) {
            throw new InvalidArgumentException(__('La instrucción para la IA debe tener entre 1 y 500 caracteres.'));
        }
        if ($body === '' || mb_strlen($body) > 4000) {
            throw new InvalidArgumentException(__('La nota debe tener entre 1 y 4.000 caracteres.'));
        }
        $flow = ChatActor::flowId($userId);
        $note = ConversationNote::query()->create(['workspace_id' => $c->workspace_id, 'conversation_id' => $c->id, 'user_id' => $flow === null ? $userId : null, 'flow_id' => $flow, 'body' => $body, 'for_ai' => $forAi,
            'mentions' => $mentions !== [] ? $mentions : null]);
        ConversationEvent::record($c->workspace_id, $c->id, $forAi ? 'ai_instruction' : 'note', $userId);
        event(new InboxUpdated($c->workspace_id, $c->publicId(), 'note', $c->assignee_id));

        return $note;
    }

    /** Quita una instrucción para la IA de este chat (0.16.0): la nota queda en la historia. */
    public function clearInstruction(Conversation $c, string $noteId, string $userId): bool
    {
        $cleared = ChatInstructions::clear($c, $noteId) > 0;
        if ($cleared) {
            ConversationEvent::record($c->workspace_id, $c->id, 'ai_instruction', $userId, ['cleared' => true]);
            event(new InboxUpdated($c->workspace_id, $c->publicId(), 'note', $c->assignee_id));
        }

        return $cleared;
    }
}
