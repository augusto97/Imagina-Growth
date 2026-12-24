<?php

declare(strict_types=1);

namespace App\Domain\Cases\Listeners;

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseClaim;
use App\Domain\Cases\Support\CaseLimits;
use App\Domain\Cases\Support\CaseTexts;
use App\Domain\Commerce\Support\OrderChat;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

/**
 * «Recibirlo por WhatsApp» (0.91.0, docs/diseno/casos-pqr-ayuda.md §5): llega el mensaje que la página del caso dejó escrito, con su «(ref: C…)».
 * El chat queda unido al caso (`CaseDesk::join`) y se le contesta ahí en qué va, con su enlace. Desde entonces las novedades le llegan por ese chat.
 *
 * Quien perdió su enlace manda otro código, que no prueba nada: se le contesta solo si ese WhatsApp es del contacto del caso. Lo que no se
 * puede contestar aquí (un código cambiado, el número de otra persona) sigue como cualquier mensaje: lo atiende el agente o el equipo.
 *
 * El agente, la bienvenida y las acciones del chat no contestan encima (`handles`). Corre en la cola `default`, fuera del webhook.
 */
final class CaseClaimInbound implements ShouldQueue
{
    use InteractsWithQueue;

    public string $queue = 'default';

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(private readonly CurrentWorkspace $current, private readonly CaseDesk $desk, private readonly OrderChat $say) {}

    /** Solo un «(ref: …)» que llegó por WhatsApp. */
    public function shouldQueue(InboundMessageReceived $event): bool
    {
        return ! $event->optedOutByKeyword && $event->conversationId !== null && ($event->hints === null || ($event->hints->whatsapp && $event->hints->ref));
    }

    public function handle(InboundMessageReceived $event): void
    {
        $workspace = $this->shouldQueue($event) ? Workspace::query()->find($event->workspaceId) : null;
        if ($workspace !== null) {
            $this->current->run($workspace, fn () => $this->answer($workspace, $event));
        }
    }

    /** ¿Ese mensaje lo contestamos aquí? Corre con el espacio de trabajo activo; con cualquier otro texto no consulta nada. */
    public static function handles(Conversation $chat, Message $message): bool
    {
        return self::caseOf($chat, $message) !== null;
    }

    private function answer(Workspace $workspace, InboundMessageReceived $event): void
    {
        $message = Message::query()->find($event->messageId);
        $chat = Conversation::query()->find($event->conversationId);
        $case = $message !== null && $chat !== null ? self::caseOf($chat, $message) : null;
        if ($message === null || $chat === null || $case === null || ! CaseLimits::allow('claim:'.$chat->id, CaseLimits::max('claims_per_chat_per_day'))) {
            return;
        }
        $case = $this->desk->join($case, $chat, CaseClaim::proves($case, self::said($message)['proof'] ?? null));
        // Con otro asistente en el chat Meta no deja escribirle ahí: le sigue llegando por donde le llegaba.
        if (! OtherAssistant::waiting($message)) {
            $this->say->say($chat, CaseTexts::here($workspace, $case), null, 'case-claim:'.$message->id, 'auto');
        }
    }

    private static function caseOf(Conversation $chat, Message $message): ?SupportCase
    {
        $said = self::said($message);
        $case = $said !== null ? SupportCase::query()->where('number', $said['number'])->first() : null;
        if ($said === null || $case === null || $case->contact_id === null) {
            return null; // sin contacto: la persona pidió borrar sus datos
        }

        return ($said['proof'] !== null ? CaseClaim::proves($case, $said['proof']) : $case->contact_id === $chat->contact_id) ? $case : null;
    }

    /** @return array{number: int, proof: string|null}|null */
    private static function said(Message $message): ?array
    {
        $text = ((array) $message->payload)['text'] ?? null;

        return $message->direction === 'in' && $message->channel === Channel::WhatsApp ? CaseClaim::in(is_string($text) ? $text : null) : null;
    }
}
