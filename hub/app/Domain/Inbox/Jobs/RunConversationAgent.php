<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Jobs;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Support\NothingToAnswer;
use App\Domain\Inbox\Support\PersonalTalk;
use App\Domain\Inbox\Support\TeamStepsIn;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Intelligence\Ai\Agent\Support\InterruptedTurns;
use App\Domain\Intelligence\Ai\Agent\Support\MailTraffic;
use App\Domain\Intelligence\Ai\Support\AiDeadline;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * El agente de IA atiende un chat (cola `ai:live`): responde, sugiere o pasa a una persona.
 *
 * Sale con la espera que decide `AgentAttention` (0.8.0): unos segundos o los minutos que se le da al equipo para
 * responder. Al correr atiende **el último mensaje** del chat y solo si nadie lo respondió todavía (ni una persona ni la
 * IA) y la IA no lo atendió ya: así varios mensajes seguidos se contestan una vez y, si alguien del equipo respondió
 * mientras tanto, la IA no se mete. Un candado por conversación evita dos respuestas a la vez.
 *
 * Espera a que la persona termine de escribir (0.12.0): si el último mensaje no es el de este trabajo y llegó hace menos
 * de `igr-ai.agent.debounce_seconds`, no hace nada; el trabajo de ese mensaje (que sale unos segundos después) responde
 * todo junto.
 *
 * Espera lo que se está entendiendo (0.16.0): mientras una nota de voz se transcribe o una foto se describe, se vuelve a
 * encolar cada `igr-ai.media.poll_seconds` (`waited` cuenta las vueltas) hasta `wait_seconds`.
 *
 * Nadie se queda sin respuesta por una falla (0.77.0): toda la espera a la IA cabe en `AI_SECONDS`, un turno que quedó a
 * mitad se vuelve a intentar sin repetir lo que ya salió (`InterruptedTurns`) y, si se acaban los intentos, el chat pasa a
 * una persona (`failed`).
 */
final class RunConversationAgent implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 150;

    public int $backoff = 10;

    /** Espera la hora de cierre (0.78.0, `atClosing`). Con valor aquí y no en el constructor: los trabajos ya encolados no lo traen. */
    public bool $atClosing = false;

    /** Cuántas veces ha vuelto a mirar porque alguien del equipo escribió y todavía lo puede deshacer (0.88.0, `HeldSends`). */
    public int $held = 0;

    /** Lo que puede esperar a la IA: menos que `timeout`, para alcanzar a pasar el chat. */
    private const AI_SECONDS = 130;

    /** Con otra respuesta de este chat en curso, en cuántos segundos vuelve a mirar. */
    private const BUSY_SECONDS = 3;

    /** Cuántas veces vuelve a mirar (cada `igr-ai.media.poll_seconds`) si un mensaje que suena a familia ya se leyó con contexto. */
    private const UNREAD_POLLS = 3;

    /** El motivo del traspaso cuando se acaban los intentos. */
    public const GAVE_UP = 'ai_failed';

    /** Turnos que no atendieron el mensaje: se cayó a mitad, la IA no estaba o el equipo se encargó antes de que saliera. */
    private const NOT_ATTENDED = [InterruptedTurns::REASON, SalesAgent::UNAVAILABLE, TeamStepsIn::REASON];

    public function __construct(public string $workspaceIdValue, public string $conversationId, public string $messageId, public int $waited = 0)
    {
        $this->onQueue('ai:live');
    }

    /**
     * Con «solo fuera de tu horario» (0.78.0): un mensaje que llegó en horario espera al equipo hasta que el negocio cierra. Si
     * a esa hora sigue sin respuesta, lo atiende la IA.
     */
    public static function atClosing(Conversation $conversation, Message $message, CarbonInterface $closing, int $waited = 0): void
    {
        $job = new self($conversation->workspace_id, $conversation->id, $message->id, $waited);
        $job->atClosing = true;
        dispatch($job)->delay($closing);
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(ConversationAgent $agent): void
    {
        $lock = Cache::lock('igr-agent:conversation:'.$this->conversationId, 170);
        if (! $lock->get()) {
            // Otra respuesta de este chat está en curso: se vuelve a mirar en unos segundos, con un trabajo nuevo para que
            // esperar no gaste los intentos (una respuesta puede tardar más que los tres juntos). El proceso no se queda
            // esperando (0.84.0): con uno o dos, un cliente que escribe seguido dejaba a los demás sin respuesta.
            dispatch($this->again())->delay(self::BUSY_SECONDS);

            return;
        }
        try {
            $next = AiDeadline::within(self::AI_SECONDS, fn () => $this->run($agent));
        } finally {
            $lock->release();
        }
        // Lo que vuelve a la cola se encola ya sin el candado: con la cola en el mismo proceso se esperaría a sí mismo.
        if ($next instanceof self) {
            dispatch($next);
        }
    }

    /**
     * Se acabaron los intentos (0.77.0): si el cliente sigue sin respuesta, el chat pasa a una persona y la IA sigue con los
     * mensajes que lleguen. Corre sin el middleware del trabajo.
     */
    public function failed(?Throwable $e = null): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace === null) {
            return;
        }
        app(CurrentWorkspace::class)->run($workspace, function (): void {
            $conversation = Conversation::query()->find($this->conversationId);
            $latest = $conversation !== null ? $this->latest($conversation) : null;
            // Con un mensaje más nuevo, lo atiende el trabajo de ese mensaje. Un chat ya pasado no se avisa dos veces.
            if ($conversation === null || $latest === null || $latest->id !== $this->messageId || $conversation->ai_mode !== 'auto' || $conversation->ai_hold === 'handoff'
                || OtherAssistant::holds($conversation) || InterruptedTurns::settle($conversation, $latest) || self::answered($conversation, $latest) || self::attended($latest)) {
                return;
            }
            if (NothingToAnswer::onFailure($conversation, $latest)) {
                return; // solo se despidió (0.96.3): no hay nada que pasarle a nadie
            }
            app(UpdateConversation::class)->handoff($conversation, self::GAVE_UP, 'ai', keepAi: true);
        });
    }

    /** Atiende el último mensaje del chat, o devuelve el trabajo que vuelve a mirarlo más tarde. */
    private function run(ConversationAgent $agent): ?self
    {
        $conversation = Conversation::query()->find($this->conversationId);
        // Si alguien apagó la IA, bloqueó el chat (0.80.0) o lo cerró (0.84.0) mientras esperaba en la cola, no responde. Tampoco si
        // lo tiene otro asistente conectado al número (0.87.0): serían dos contestándole a la misma persona.
        if ($conversation === null || $conversation->ai_mode === 'off' || $conversation->status === 'closed' || $conversation->isBlocked() || OtherAssistant::holds($conversation)) {
            return null;
        }
        // Familia, amigos, equipo o proveedor (lote 0.4.2), un tipo propio sin la IA (0.11.0) o el mensaje ya se leyó, con
        // seguridad, como charla personal: el agente de ventas no responde ni sugiere.
        if (PersonalTalk::inChat($conversation) || ! ContactRelationship::contactAiReplies(Contact::query()->find($conversation->contact_id))) {
            return null;
        }
        $latest = $this->latest($conversation);
        // Un intento anterior se cayó a mitad (0.77.0): si su respuesta alcanzó a salir, se cierra; si no, se vuelve a responder.
        if ($latest === null || InterruptedTurns::settle($conversation, $latest) || self::answered($conversation, $latest) || self::attended($latest)) {
            return null;
        }
        // Solo se despidió y el chat ya no espera (0.96.3): a la IA le tocaba más tarde y no hay nada que contestar.
        if (NothingToAnswer::told($conversation)) {
            return null;
        }
        // Alguien del equipo ya escribió y todavía lo puede deshacer (0.88.0): si sale, contestó él; si lo deshace, le toca a la IA.
        if (HeldSends::pending($conversation->id)) {
            $again = $this->again();
            $again->held++;

            return $this->held < HeldSends::LOOKS ? $again->delay(HeldSends::LOOK_SECONDS) : null;
        }
        if ($this->atClosing && ! $this->closed($conversation, $latest)) {
            return null;
        }
        // La persona sigue escribiendo: el trabajo de su último mensaje lo responde todo junto.
        $quiet = max(0, (int) config('igr-ai.agent.debounce_seconds', 5), MailTraffic::wait($latest));
        if ($latest->id !== $this->messageId && $quiet > 0 && $latest->created_at !== null && $latest->created_at->greaterThan(now()->subSeconds($quiet))) {
            return null;
        }
        // Con el número en pausa o desconectado la IA no atiende. Si Meta lo está reconectando (0.75.0), espera a que vuelva: una
        // respuesta escrita ahora saldría tarde y sin ver lo que el cliente siga escribiendo.
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        if ($account !== null && ! $account->isActive()) {
            return $account->acceptsSends() && $latest->id === $this->messageId
                ? (new self($this->workspaceIdValue, $conversation->id, $latest->id))->delay(now()->addMinutes((int) config('igr-messaging.meta.reconnect.retry_minutes', 5)))
                : null;
        }
        // Escucha y ve (0.16.0): una nota de voz, una foto o un PDF del cliente se sigue entendiendo: vuelve a mirar en unos
        // segundos, hasta `igr-ai.media.wait_seconds`; después responde con lo que haya (y, si no entendió nada, aplica
        // `handoff_rules.unreadable_media`).
        $poll = max(1, (int) config('igr-ai.media.poll_seconds', 5));
        // Suena a familia y todavía no se lee con su contexto (0.84.0): espera un momento; si nadie lo leyó, responde.
        if ($this->waited < self::UNREAD_POLLS && $latest->id === $this->messageId && PersonalTalk::unread($conversation)) {
            return $this->lookAgain($conversation, $latest, $poll);
        }
        if ($this->waited < (int) ceil(max(0, (int) config('igr-ai.media.wait_seconds', 60)) / $poll) && MediaUnderstanding::waitingIn($conversation, $latest)) {
            return $this->lookAgain($conversation, $latest, $poll);
        }
        $agent->onInbound($conversation, $latest);

        return null;
    }

    /** Este mismo trabajo, otra vez. */
    private function again(): self
    {
        $job = new self($this->workspaceIdValue, $this->conversationId, $this->messageId, $this->waited);
        $job->atClosing = $this->atClosing;
        $job->held = $this->held;

        return $job;
    }

    /** El mismo chat dentro de unos segundos, con una vuelta más en la cuenta. */
    private function lookAgain(Conversation $conversation, Message $latest, int $seconds): self
    {
        return (new self($this->workspaceIdValue, $conversation->id, $latest->id, $this->waited + 1))->delay($seconds);
    }

    /** ¿Ya le toca a la IA lo que esperaba el cierre? No, si llegó otro mensaje, el equipo cerró el chat o el horario cambió. */
    private function closed(Conversation $conversation, Message $latest): bool
    {
        if ($latest->id !== $this->messageId || $conversation->awaiting_since === null || $conversation->status === 'closed') {
            return false;
        }
        $settings = AgentSettings::current($conversation->workspace_id);
        $workspace = Workspace::query()->findOrFail($conversation->workspace_id);
        if (AgentAttention::delay($conversation, $settings, $workspace) !== null) {
            return true;
        }
        // Ahora cierra más tarde: vuelve a esperar (con tope, por si el horario no deja de moverse).
        $closing = AgentAttention::atClosing($conversation, $settings, $workspace);
        if ($closing !== null && $this->waited < 3) {
            self::atClosing($conversation, $latest, $closing, $this->waited + 1);
        }

        return false;
    }

    /** El último mensaje del cliente si todavía espera un turno: nadie lo respondió ni lo atendió (0.87.0, `TellTeamAnswer`). */
    public static function waiting(Conversation $conversation): ?Message
    {
        $latest = Message::query()->where('conversation_id', $conversation->id)->asked()->orderByDesc('id')->first();

        return $latest === null || self::answered($conversation, $latest) || self::attended($latest) ? null : $latest;
    }

    private function latest(Conversation $conversation): ?Message
    {
        return Message::query()->where('conversation_id', $conversation->id)->asked()->orderByDesc('id')->first()
            ?? Message::query()->find($this->messageId);
    }

    /**
     * La IA ya atendió este mensaje, aunque no haya enviado nada (lo bloqueó, lo pasó, espera revisión). Un turno que pasó el
     * chat a otro agente (0.23.0, `transferred`) no responde: si el proceso se cayó antes de que el agente nuevo contestara,
     * el mensaje todavía espera respuesta.
     */
    private static function attended(Message $inbound): bool
    {
        return DB::table('ai_agent_turns')->where('workspace_id', $inbound->workspace_id)->where('inbound_message_id', $inbound->id)->where('status', '!=', 'transferred')
            ->where(fn ($q) => $q->whereNull('handoff_reason')->orWhereNotIn('handoff_reason', self::NOT_ATTENDED))->exists();
    }

    /**
     * Alguien ya respondió este mensaje: una persona escribió después (`TeamStepsIn`) o la IA respondió este mensaje o uno más
     * nuevo. Lo que la IA envió para un mensaje anterior no cuenta (0.12.0): se armó antes de que este llegara y no lo
     * contesta. Tampoco el «en un momento te respondemos» de cuando la IA no estaba (0.77.0).
     */
    public static function answered(Conversation $conversation, Message $inbound): bool
    {
        return TeamStepsIn::wrote($conversation->id, $inbound->id) || DB::table('ai_agent_turns')->where('conversation_id', $conversation->id)->where('inbound_message_id', '>=', $inbound->id)
            ->whereNotNull('reply_message_id')->where(fn ($q) => $q->whereNull('handoff_reason')->orWhere('handoff_reason', '!=', SalesAgent::UNAVAILABLE))->exists();
    }
}
