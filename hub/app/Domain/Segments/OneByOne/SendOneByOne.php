<?php

declare(strict_types=1);

namespace App\Domain\Segments\OneByOne;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Actions\StartConversation;
use App\Domain\Inbox\Models\ChatRecovery;
use App\Domain\Inbox\Support\ChatTaken;
use App\Domain\Intelligence\Ai\Features\Reactivation\ReactivationWriter;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\Message;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * «Enviar» de «Escribirles uno por uno» (0.27.0, K4): **una** persona, el texto que la persona del equipo revisó. Nunca
 * un envío masivo: la pantalla manda de a uno y cada envío pasa por el despachador y su `SendPolicy` (consentimiento,
 * horario legal, ventana de 24 h, frecuencia):
 *
 * - `text` (ventana abierta): texto libre en su chat con `SendInboxMessage` (queda con su autor, como en la bandeja).
 * - `template` (WhatsApp, ventana cerrada): la plantilla de marketing aprobada en su chat; si no tiene chat de WhatsApp
 *   se abre como «Nuevo chat» (`StartConversation`). El texto va en `bandeja.mensaje` y `reactivacion.mensaje`.
 * - `email`: correo de marketing por el despachador.
 *
 * Idempotente: la misma `client_id` nunca envía dos veces, y a quien ya le escribiste desde esta lista en las últimas
 * `REPEAT_HOURS` no se le vuelve a enviar con otra (`already_sent`). Deja auditoría `segment.one_by_one_sent` (sin el
 * texto ni datos de la persona). Corre con el espacio de trabajo activo.
 */
final class SendOneByOne
{
    public const REPEAT_HOURS = 20;

    public function __construct(
        private readonly SendInboxMessage $inbox,
        private readonly StartConversation $start,
        private readonly MessageDispatcher $dispatcher,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @return array{status: string, message_id: string|null, until: string|null, reason: string|null, channel: string|null, mode: string}
     *
     * @throws \InvalidArgumentException con el motivo en palabras (lo que dice `SendInboxMessage` o «Nuevo chat»)
     * @throws ChatTaken
     */
    public function handle(Workspace $workspace, OneByOneSource $source, Contact $contact, string $text, string $userId, string $clientId): array
    {
        $route = OneByOneReach::route($workspace->id, $contact);
        $text = trim($text);
        $base = ['channel' => $route['channel'], 'mode' => $route['mode']];
        $sentKey = OneByOneList::sentKey($workspace->id, $source->sentScope(), $contact->id);
        $mark = Cache::get($sentKey);
        if (is_array($mark) && ($mark['client_id'] ?? null) !== $clientId && is_string($mark['at'] ?? null)
            && CarbonImmutable::parse($mark['at'])->greaterThan(CarbonImmutable::now()->subHours(self::REPEAT_HOURS))) {
            return $base + ['status' => DispatchResult::DENIED, 'message_id' => null, 'until' => null, 'reason' => 'already_sent'];
        }
        if ($route['mode'] === 'none') {
            return $base + ['status' => DispatchResult::DENIED, 'message_id' => null, 'until' => null, 'reason' => (string) $route['reason']];
        }

        if ($route['mode'] === 'email') {
            $dispatched = $this->dispatcher->dispatch(new OutboundMessage(
                workspaceId: $workspace->id,
                contactId: $contact->id,
                channel: Channel::Email,
                kind: MessageKind::Marketing,
                sourceType: 'inbox',
                sourceId: $source->segment?->id,
                context: ['subject' => __('Hola de nuevo desde :business', ['business' => $workspace->name]), 'text' => $text],
                idempotencyKey: 'onebyone:'.$source->key.':'.$contact->id.':'.$clientId,
                humanAgent: true,
            ));
            $result = [
                'status' => $dispatched->status,
                'message_id' => $dispatched->messageId !== null ? PrefixedId::encode(Message::ID_PREFIX, $dispatched->messageId) : null,
                'until' => $dispatched->until?->toIso8601String(),
                'reason' => $dispatched->reason,
            ];
        } else {
            if ($route['mode'] === 'template') {
                // Una variable de plantilla de WhatsApp no admite saltos de línea: una línea, hasta el tope de la plantilla.
                $text = trim((string) preg_replace('/\s+/u', ' ', $text));
                $text = mb_strlen($text) > ReactivationWriter::TEMPLATE_MAX ? rtrim(mb_substr($text, 0, ReactivationWriter::TEMPLATE_MAX - 1)).'…' : $text;
            }
            $conversation = $route['conversation'];
            if ($conversation === null) {
                // Sin chat de WhatsApp: se abre como «Nuevo chat» (C1), en el WhatsApp por defecto, sin enviar nada.
                $conversation = $this->start->handle($workspace, $contact, null, null, $route['account'], $userId, true)['conversation'];
            }
            $input = $route['mode'] === 'text'
                ? ['type' => 'text', 'client_id' => $clientId, 'text' => $text]
                : ['type' => 'template', 'client_id' => $clientId, 'template_id' => PrefixedId::encode(Template::ID_PREFIX, (string) $route['template_id']),
                    'variables' => ['mensaje' => $text], 'also' => ['reactivacion', 'seguimiento']];
            $sent = $this->inbox->handle($conversation, $input, $userId);
            $result = ['status' => $sent['status'], 'message_id' => $sent['message_id'], 'until' => $sent['until'], 'reason' => $sent['reason']];
        }

        if ($result['status'] === DispatchResult::QUEUED) {
            Cache::put($sentKey, ['at' => CarbonImmutable::now()->toIso8601String(), 'channel' => $route['channel'], 'client_id' => $clientId], now()->addDays(OneByOneList::SENT_DAYS));
            $this->audit->handle('segment.one_by_one_sent', $contact, ['source' => $source->key, 'channel' => $route['channel'], 'mode' => $route['mode']], $workspace->id, null, $userId);
            if ($source->isLostSales()) {
                $this->recovery($workspace, $source, $contact, $route['channel'], $result['message_id'], $userId);
            }
        }

        return $base + $result;
    }

    /**
     * El mensaje para recuperar una venta que se quedó (0.50.0): queda en `chat_recoveries` con la causa y el valor del
     * momento, así el informe dice cuántas se recuperaron (un pedido pagado en los `LostSales::RECOVERY_DAYS` siguientes).
     */
    private function recovery(Workspace $workspace, OneByOneSource $source, Contact $contact, ?string $channel, ?string $messageId, string $userId): void
    {
        $row = $source->lost($contact);
        if ($row === null) {
            return;
        }
        ChatRecovery::query()->create([
            'workspace_id' => $workspace->id,
            'contact_id' => $contact->id,
            'conversation_id' => $row['conversation_id'],
            'cause' => $row['cause'],
            'value_ws' => $row['value'],
            'channel' => $channel,
            'message_id' => PrefixedId::decode(Message::ID_PREFIX, $messageId),
            'user_id' => $userId !== '' ? $userId : null,
            'sent_at' => CarbonImmutable::now(),
        ]);
    }
}
