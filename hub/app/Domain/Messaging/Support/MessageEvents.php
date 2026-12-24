<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\HubEvents;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Eventos message.* del hub (eventos.md §4.6, contrato v3). Un error al
 * escribir el evento nunca tumba el envío: se registra y se sigue.
 *
 * El chat de la web (0.21.0) no emite `message.*`: sus mensajes ya quedan en la conversación
 * (docs/diseno/chat-web.md §3.1).
 *
 * `CHANNELS` y `SOURCE_TYPES` son **los** valores de `channel` y `source_type` que aceptan los esquemas `message.*`
 * (contrato v10, 0.44.1): Messenger e Instagram mandan sus estados como cualquier canal, y los orígenes son todos los
 * que el hub escribe en `messages.source_type` (salvo los de `OtherAssistant::ELSEWHERE`, que no emiten). Una prueba amarra
 * los once esquemas a estas listas y revisa que todo `sourceType` del código esté aquí.
 */
final class MessageEvents
{
    /** @var list<string> */
    public const CHANNELS = ['email', 'whatsapp', 'sms', 'messenger', 'instagram'];

    /** @var list<string> */
    public const SOURCE_TYPES = [
        'flow', 'campaign', 'inbox', 'api', 'system',
        'call', 'loyalty', 'referral', 'wallet', 'widget', 'comment_reply',
    ];

    public function __construct(private readonly HubEvents $hubEvents) {}

    /**
     * @param  array<string, mixed>  $extra
     * @param  string|null  $eventId  fijo cuando lo que lo causó se puede repetir (0.84.0): el mismo ID no cuenta dos veces
     * @param  bool  $startsFlows  ¿puede empezar automatizaciones? (0.87.0, `EventIngested::$startsFlows`)
     */
    public function emit(Workspace $workspace, Message $message, string $event, array $extra = [], ?CarbonInterface $at = null, ?string $eventId = null, bool $startsFlows = true): void
    {
        // El chat de la web y los avisos del navegador (0.57.0) no están en el contrato de eventos: su atribución sale de
        // MariaDB (enlaces rastreados), sin `message.*`.
        if ($message->channel === Channel::Web || $message->channel === Channel::Push) {
            return;
        }
        // Lo escrito desde la app del celular, el historial copiado y lo que contestó otro asistente (0.87.0) no pasaron por la
        // plataforma: tampoco cuando los citan (0.79.0; antes quedaba un error en el registro por cada respuesta).
        if (in_array($message->source_type, OtherAssistant::ELSEWHERE, true)) {
            return;
        }
        try {
            $this->hubEvents->emit($workspace, $event, $message->eventProperties() + array_filter($extra, fn ($v) => $v !== null), $message->contact_id, null, $at, $eventId, startsFlows: $startsFlows);
        } catch (Throwable $e) {
            report($e);
            Log::warning('igr.messaging.event_failed', ['event' => $event, 'message' => $message->id]);
        }
    }
}
