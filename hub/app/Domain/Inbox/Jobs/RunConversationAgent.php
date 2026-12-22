<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Jobs;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Messaging\Coexistence\BusinessAppMessages;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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
 */
final class RunConversationAgent implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 150;

    public function __construct(public string $workspaceIdValue, public string $conversationId, public string $messageId, public int $waited = 0)
    {
        $this->onQueue('ai:live');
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
        try {
            Cache::lock('igr-agent:conversation:'.$this->conversationId, 170)->block(30, fn () => $this->run($agent));
        } catch (LockTimeoutException) {
            // Otra respuesta de este chat está en curso: se vuelve a mirar en unos segundos.
            $this->release(15);
        }
    }

    private function run(ConversationAgent $agent): void
    {
        $conversation = Conversation::query()->find($this->conversationId);
        // Si alguien apagó la IA mientras esperaba en la cola, no responde.
        if ($conversation === null || $conversation->ai_mode === 'off') {
            return;
        }
        // Familia, amigos, equipo o proveedor (lote 0.4.2), un tipo propio sin la IA (0.11.0) o el mensaje ya se leyó como
        // charla personal: el agente de ventas no responde ni sugiere.
        if ($conversation->intent === 'personal' || ! ContactRelationship::contactAiReplies(Contact::query()->find($conversation->contact_id))) {
            return;
        }
        $latest = Message::query()->where('conversation_id', $conversation->id)->where('direction', 'in')->orderByDesc('id')->first()
            ?? Message::query()->find($this->messageId);
        // Un turno que pasó el chat a otro agente (0.23.0, `transferred`) no responde: si el proceso se cayó antes de que el
        // agente nuevo contestara, este mensaje todavía espera respuesta.
        if ($latest === null || self::answered($conversation, $latest)
            || DB::table('ai_agent_turns')->where('inbound_message_id', $latest->id)->where('status', '!=', 'transferred')->exists()) {
            return;
        }
        // La persona sigue escribiendo: el trabajo de su último mensaje lo responde todo junto.
        $quiet = max(0, (int) config('igr-ai.agent.debounce_seconds', 5));
        if ($latest->id !== $this->messageId && $quiet > 0 && $latest->created_at !== null && $latest->created_at->greaterThan(now()->subSeconds($quiet))) {
            return;
        }
        // Con el número en pausa o desconectado la IA no atiende. Si Meta lo está reconectando (0.75.0), espera a que vuelva: una
        // respuesta escrita ahora saldría tarde y sin ver lo que el cliente siga escribiendo.
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        if ($account !== null && ! $account->isActive()) {
            if ($account->acceptsSends() && $latest->id === $this->messageId) {
                self::dispatch($this->workspaceIdValue, $conversation->id, $latest->id)->delay(now()->addMinutes((int) config('igr-messaging.meta.reconnect.retry_minutes', 5)));
            }

            return;
        }
        // Escucha y ve (0.16.0): una nota de voz, una foto o un PDF del cliente se sigue entendiendo: vuelve a mirar en unos
        // segundos, hasta `igr-ai.media.wait_seconds`; después responde con lo que haya (y, si no entendió nada, aplica
        // `handoff_rules.unreadable_media`).
        $poll = max(1, (int) config('igr-ai.media.poll_seconds', 5));
        if ($this->waited < (int) ceil(max(0, (int) config('igr-ai.media.wait_seconds', 60)) / $poll) && MediaUnderstanding::waitingIn($conversation, $latest)) {
            self::dispatch($this->workspaceIdValue, $conversation->id, $latest->id, $this->waited + 1)->delay($poll);

            return;
        }
        $agent->onInbound($conversation, $latest);
    }

    /**
     * Alguien ya respondió este mensaje: una persona escribió después (desde la bandeja o el celular) o la IA respondió
     * este mensaje o uno más nuevo. «Después» por el ULID, que ordena en el tiempo con milisegundos (la hora del registro
     * solo tiene segundos). Lo que la IA envió para un mensaje anterior no cuenta (0.12.0): se armó antes de que este
     * llegara y no lo contesta.
     */
    public static function answered(Conversation $conversation, Message $inbound): bool
    {
        $person = Message::query()->where('conversation_id', $conversation->id)->where('direction', 'out')
            ->whereIn('source_type', ['inbox', ...BusinessAppMessages::SOURCES])->where('id', '>', $inbound->id)
            ->where(fn ($q) => $q->whereNull('idempotency_key')->orWhere(fn ($q) => $q->where('idempotency_key', 'not like', 'agent:%')->where('idempotency_key', 'not like', AutoReply::KEY_PREFIX.'%')))->exists();

        return $person || DB::table('ai_agent_turns')->where('conversation_id', $conversation->id)->where('inbound_message_id', '>=', $inbound->id)
            ->whereNotNull('reply_message_id')->exists();
    }
}
