<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Tasks;

use App\Domain\Bookings\Chat\ChatSlots;
use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TeamMembership;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * La única salida de una acción del chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §7.3 y §8.6): la da por terminada
 * una sola vez, devuelve la IA del chat a como estaba, deja la nota con lo que respondió, el evento y un aviso a quien la
 * inició. No le escribe al cliente: eso lo hace quien la termina (`AdvanceChatTask`, `ChatBookingReply`). Corre con el
 * espacio de trabajo activo.
 */
final class EndChatTask
{
    /** Después de estos sigue una persona: el tiempo máximo de respuesta vuelve a contar. */
    public const NEEDS_PERSON = ['asked_person', 'upset', 'other_topic', 'not_understood', 'too_long', 'send_failed', 'channel_down'];

    /** Lo decidió el equipo o el sistema: ya se sabe y no se avisa. */
    private const QUIET = ['team_stopped', 'team_wrote', 'taken', 'chat_closed', 'merged'];

    private const NOTICE_MAX = 300;

    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * Termina la acción que corre en ese chat, si hay una.
     *
     * @param  string  $actor  el id de quien la detuvo, `ai` o `system`
     */
    public function inChat(Conversation $conversation, string $reason, string $actor = 'system'): bool
    {
        // Casi ningún chat tiene una: con la marca del chat basta para no consultar.
        if ($conversation->ai_hold !== 'task') {
            return false;
        }
        $task = ChatTasks::live($conversation->id);

        return $task !== null && $this->handle($task, $reason, $actor, conversation: $conversation);
    }

    /**
     * La persona agendó (`booked`) o apartó una hora que falta pagar (`held`) desde la acción de agendar de ese chat. Lo
     * llama `ChatBookingReply`; sin una acción, no hace nada.
     *
     * @param  'booked'|'held'  $reason
     * @param  string  $bookingId  el id de la cita o de la hora apartada
     */
    public function scheduled(Conversation $conversation, string $reason, string $bookingId): bool
    {
        $task = ChatTasks::booking($conversation->id);

        return $task !== null && $this->handle($task, $reason, 'ai', $bookingId, $conversation);
    }

    /**
     * @param  string|null  $bookingId  la cita o la hora apartada que dejó
     * @return bool false si ya había terminado: solo el primero la termina y avisa
     */
    public function handle(ChatTask $task, string $reason, string $actor = 'system', ?string $bookingId = null, ?Conversation $conversation = null): bool
    {
        $status = self::statusFor($reason);
        $workspace = Workspace::query()->findOrFail($task->workspace_id);
        $conversation ??= Conversation::query()->find($task->conversation_id);
        $name = $conversation !== null ? ChatPreview::name($conversation) : __('Un cliente');
        $text = self::outcome($workspace, $task, $reason, $name, $bookingId);
        $task->forceFill([
            'status' => $status, 'end_reason' => $reason, 'active_conversation_id' => null, 'booking_id' => $bookingId ?? $task->booking_id,
            'summary' => array_filter(['title' => $text['title'], 'body' => $text['body']]),
            'ended_by' => PrefixedId::isUlid($actor) ? $actor : null, 'ended_at' => now(),
        ]);
        // Dos caminos pueden terminarla a la vez (el asesor escribe justo cuando la persona agenda): vale el primero.
        if (ChatTask::query()->whereKey($task->id)->where('status', 'running')->update($task->getDirty()) === 0) {
            $task->refresh();

            return false;
        }
        $task->syncOriginal();
        if ($conversation !== null) {
            $this->giveBack($task, $conversation, $status);
            ConversationEvent::record($task->workspace_id, $conversation->id, 'chat_task', $actor,
                ['task' => $task->publicId(), 'kind' => $task->kind, 'status' => $status, 'reason' => $reason, 'name' => ChatTasks::name($task)]);
            $this->note($task, $conversation, $reason, $text);
            if (in_array($reason, self::NEEDS_PERSON, true)) {
                WatchResponseTime::schedule($workspace, $conversation, AgentSettings::current($workspace->id));
            }
            event(new InboxUpdated($task->workspace_id, $conversation->publicId(), 'task', $conversation->assignee_id));
            $this->notify($workspace, $task, $conversation, $reason, $text, $bookingId);
        }
        $this->audit->handle('chat_task.ended', $task, ['kind' => $task->kind, 'status' => $status, 'reason' => $reason], $task->workspace_id, null, $task->ended_by);

        return true;
    }

    /**
     * La IA del chat vuelve a como estaba antes de la acción y, encima, lo que eligió el asesor al iniciarla: si sigue él,
     * queda en pausa igual que si hubiera escrito (una IA apagada o que alguien puso a mano se queda como estaba); si sigue
     * la IA y la acción salió bien, atiende el chat.
     */
    private function giveBack(ChatTask $task, Conversation $conversation, string $status): void
    {
        $prior = (array) $task->prior;
        $mode = (string) ($prior['ai_mode'] ?? 'off');
        $hold = $prior['ai_hold'] ?? null;
        $resume = isset($prior['ai_resume_at']) ? CarbonImmutable::parse((string) $prior['ai_resume_at']) : null;
        $settings = AgentSettings::current($task->workspace_id);
        if ($task->after === 'ai' && $status === 'done' && $settings->enabled) {
            $mode = in_array($settings->default_mode, ['assist', 'auto'], true) ? (string) $settings->default_mode : 'auto';
            // Si los ajustes no le darían este chat (solo atiende a los nuevos), queda puesta a mano: así lo pidió el asesor.
            $follows = AgentAttention::settingsMode($settings, $conversation, Contact::query()->find($conversation->contact_id)) === $mode;
            [$hold, $resume] = [$follows ? null : 'person', null];
        } elseif ($hold !== 'person' && ($mode === 'auto' || in_array($hold, ['team', 'handoff', 'review'], true))) {
            $hours = $settings->attentionRules()['resume_hours'];
            $until = $hours !== null ? CarbonImmutable::now()->addHours($hours) : null;
            $resume = $hold === 'team' && $until !== null && $resume !== null ? $resume->max($until) : $until;
            [$mode, $hold] = ['off', 'team'];
        }
        $conversation->forceFill(['ai_mode' => $mode, 'ai_hold' => $hold, 'ai_resume_at' => $hold === 'team' ? $resume : null])->save();
    }

    /**
     * La nota del chat: cómo terminó y lo que respondió. Cuando la detuvo el equipo sin que la persona respondiera nada, el
     * evento de la historia ya lo dice.
     *
     * @param  array{title: string, body: string}  $text
     */
    private function note(ChatTask $task, Conversation $conversation, string $reason, array $text): void
    {
        $answers = $reason !== 'answered' ? QuestionsTask::summary($task) : '';
        if (in_array($reason, self::QUIET, true) && $answers === '') {
            return;
        }
        $body = in_array($reason, self::QUIET, true) ? '' : trim($text['title'].'. '.$text['body']);
        ConversationNote::query()->create([
            'workspace_id' => $task->workspace_id, 'conversation_id' => $conversation->id, 'user_id' => null,
            'body' => mb_substr(trim($body.($answers !== '' ? "\n".__('Alcanzó a responder: :answers', ['answers' => $answers]) : '')), 0, 4000),
        ]);
    }

    /**
     * Un aviso a quien la inició: qué pasó. Si agendó, lleva la misma clave que el aviso de la cita: a quien le tocan los dos
     * le llega uno.
     *
     * @param  array{title: string, body: string}  $text
     */
    private function notify(Workspace $workspace, ChatTask $task, Conversation $conversation, string $reason, array $text, ?string $bookingId): void
    {
        if (in_array($reason, self::QUIET, true)) {
            return;
        }
        // Al que sigue con el chat también, si no es quien la inició: es quien tiene que responder.
        $people = array_filter([$task->started_by, in_array($reason, self::NEEDS_PERSON, true) ? $conversation->assignee_id : null],
            fn (?string $id) => $id !== null && TeamMembership::has($workspace->id, $id));
        if ($people === []) {
            $people = array_filter([ChatTasks::person($task, $conversation)?->id]);
        }
        if ($people === []) {
            return;
        }
        $appointment = $reason === 'booked' && $bookingId !== null ? Appointment::query()->find($bookingId) : null;
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'conversation.task_ended', group: 'conversations', title: $text['title'], body: $text['body'] !== '' ? $text['body'] : null,
            path: 'bandeja/'.$conversation->publicId(),
            dedupe: $appointment !== null ? 'appointment:'.$appointment->id.':booked:'.$appointment->starts_at->getTimestamp() : 'chat_task:'.$task->id,
            subjectType: 'conversation', subjectId: $conversation->id, userIds: array_values(array_unique($people)), contactId: $task->contact_id,
            privateBody: $reason === 'answered',
        ));
    }

    /**
     * Qué pasó, en palabras del equipo: el título del aviso y lo que sigue.
     *
     * @return array{title: string, body: string}
     */
    private static function outcome(Workspace $workspace, ChatTask $task, string $reason, string $name, ?string $bookingId): array
    {
        $booking = $task->kind === 'booking';
        $stopped = $booking ? __('Detuvimos la agenda.') : __('Detuvimos las preguntas.');
        [$title, $body] = match ($reason) {
            'booked', 'held' => self::scheduledText($workspace, $task, $reason, $name, $bookingId),
            'answered' => [__(':name respondió «:set»', ['name' => $name, 'set' => (string) ChatTasks::name($task)]), QuestionsTask::summary($task)],
            'asked_person' => [__(':name pidió hablar con alguien', ['name' => $name]), $stopped],
            'upset' => [__(':name tiene un reclamo', ['name' => $name]), $stopped],
            'not_now' => [__(':name dijo que ahora no', ['name' => $name]), $booking ? __('Cerramos la agenda.') : __('Cerramos las preguntas.')],
            'other_topic' => [__(':name preguntó por otra cosa', ['name' => $name]),
                $booking ? __('Detuvimos la agenda para que le respondas.') : __('Detuvimos las preguntas para que le respondas.')],
            'not_understood' => [__('No entendimos dos respuestas de :name', ['name' => $name]), __('Sigue tú.')],
            'no_answer' => [self::noAnswer($name), $booking ? __('Cerramos la agenda.') : __('Cerramos las preguntas.')],
            'too_long' => [$booking ? __('La agenda con :name tomó demasiado', ['name' => $name]) : __('Las preguntas a :name tomaron demasiado', ['name' => $name]), __('Sigue tú.')],
            'opt_out' => [__(':name pidió no recibir más mensajes', ['name' => $name]), $stopped],
            'channel_down' => [__('El número no está enviando mensajes', ['name' => $name]), $booking ? __('Detuvimos la agenda con :name.', ['name' => $name]) : __('Detuvimos las preguntas a :name.', ['name' => $name])],
            'send_failed' => [__('No salió el mensaje para :name', ['name' => $name]), $stopped.' '.__('Sigue tú.')],
            'other_assistant' => [__('Otro asistente atiende ahora a :name', ['name' => $name]), $stopped],
            default => ['', ''],
        };

        return ['title' => $title, 'body' => mb_strlen($body) > self::NOTICE_MAX && $reason !== 'answered' ? mb_substr($body, 0, self::NOTICE_MAX - 1).'…' : $body];
    }

    /** @return array{0: string, 1: string} */
    private static function scheduledText(Workspace $workspace, ChatTask $task, string $reason, string $name, ?string $bookingId): array
    {
        $booking = $reason === 'held' ? BookingHold::query()->find($bookingId) : Appointment::query()->find($bookingId);
        $service = $booking !== null ? (string) BookingService::query()->whereKey($booking->service_id)->value('name') : (string) ChatTasks::name($task);
        $when = $booking !== null ? mb_ucfirst(ChatSlots::when($workspace, CarbonImmutable::instance($booking->starts_at))).'.' : '';
        if ($booking instanceof BookingHold) {
            $until = CarbonImmutable::instance($booking->pay_until);
            $amount = ChatSlots::money($booking->price, $booking->currency);
            $vars = ['amount' => (float) $booking->balance() > 0 ? __(':amount de anticipo', ['amount' => $amount]) : $amount];
            $tz = ChatSlots::timezone($workspace);

            return [__(':name apartó :service', ['name' => $name, 'service' => $service]), $when.' '.($until->setTimezone($tz)->isSameDay(now()->setTimezone($tz))
                ? __('Tiene hasta las :until para pagar :amount.', $vars + ['until' => PublicBooking::time($until, $tz)])
                : __('Tiene hasta el :until para pagar :amount.', $vars + ['until' => ChatSlots::when($workspace, $until)]))];
        }

        return [__(':name agendó: :service', ['name' => $name, 'service' => $service]), $when];
    }

    private static function noAnswer(string $name): string
    {
        $minutes = (int) config('igr-inbox.tasks.no_answer_minutes', 120);

        return $minutes % 60 === 0
            ? trans_choice('{1} :name no respondió en 1 hora|[2,*] :name no respondió en :count horas', intdiv($minutes, 60), ['name' => $name])
            : __(':name no respondió en :count minutos', ['name' => $name, 'count' => $minutes]);
    }

    private static function statusFor(string $reason): string
    {
        foreach (ChatTask::END_REASONS as $status => $reasons) {
            if (in_array($reason, $reasons, true)) {
                return $status;
            }
        }
        throw new InvalidArgumentException('chat_task_end_reason');
    }
}
