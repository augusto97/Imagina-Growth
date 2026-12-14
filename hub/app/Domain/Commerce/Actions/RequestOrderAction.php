<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Actions;

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderAction;
use App\Domain\Commerce\Support\OrderActionRefused;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Commerce\Support\OrderChat;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\Cache;

/**
 * Pedirle al cliente que confirme algo de su pedido desde el chat (0.48.0, `OrderActions`): cancelarlo, cambiar la
 * dirección de envío o pagarlo ya (la contraentrega con el descuento del negocio). Lo pide una persona del equipo desde el
 * panel del chat, el agente con IA (`request_order_change`, solo cancelar o la dirección) o la respuesta automática al
 * «Sí, confirmo» de la contraentrega (el pago anticipado, `auto`). La tienda no cambia aquí: sale la pregunta con dos
 * botones y `RunOrderAction` lo hace cuando el cliente toca «Sí».
 *
 * Una sola pregunta abierta por pedido y tipo (candado por pedido); la pregunta es de servicio y necesita la ventana de 24
 * horas abierta: si no sale, la acción queda `failed` y el motivo vuelve en `OrderActionRefused`.
 */
final class RequestOrderAction
{
    private const LOCK_SECONDS = 15;

    public function __construct(
        private readonly OrderChat $chat,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * El pedido de esta persona (o de sus contactos fusionados) por su ID público.
     */
    public static function orderOf(Conversation $conversation, string $publicId): Order
    {
        $contact = $conversation->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null;
        $id = PrefixedId::decode(Order::ID_PREFIX, $publicId);
        $order = $id !== null && $contact !== null
            ? Order::query()->whereKey($id)->whereIn('contact_id', ExportContactData::contactIds($contact))->first()
            : null;

        return $order ?? throw new OrderActionRefused('not_found', __('Ese pedido no es de este cliente.'), 404);
    }

    /**
     * @param  array<string, mixed>|null  $address  la dirección nueva (`address`)
     * @param  string  $actor  el ID de la persona del equipo, `ai` o `auto`
     */
    public function handle(Conversation $conversation, Order $order, string $kind, ?array $address, string $actor): OrderAction
    {
        if (! in_array($kind, OrderActions::KINDS, true)) {
            throw new OrderActionRefused('kind', __('Eso no se puede pedir de un pedido.'));
        }
        if ($conversation->contact_id === null) {
            throw new OrderActionRefused('no_chat', OrderActions::blockedMessage('no_chat'));
        }
        $site = Site::query()->find($order->site_id);
        $blocked = OrderActions::blocked($order, $site, $kind);
        if ($blocked !== null) {
            throw new OrderActionRefused($blocked, OrderActions::blockedMessage($blocked, $site));
        }
        $workspace = Workspace::query()->findOrFail($conversation->workspace_id);
        $payload = match ($kind) {
            'address' => ['address' => OrderActions::address($address ?? []) ?? throw new OrderActionRefused('address', __('Escribe la dirección completa y la ciudad.'))],
            'prepay' => OrderActions::settings($workspace)['prepay'],
            default => [],
        };
        $currency = (string) ($order->getAttribute('currency') ?? '');
        $discount = $kind === 'prepay' ? OrderActions::discount($payload, (string) $order->total, $currency) : null;

        $lock = Cache::lock('ws:'.$workspace->id.':oac:'.$order->id, self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new OrderActionRefused('busy', __('Alguien del equipo está preguntando por este pedido en este momento.'), 409);
        }
        try {
            if (self::open($order, $kind) !== null) {
                throw new OrderActionRefused('open', OrderActions::blockedMessage('open'), 409);
            }
            $action = OrderAction::query()->create([
                'workspace_id' => $workspace->id,
                'order_id' => $order->id,
                'contact_id' => $conversation->contact_id,
                'conversation_id' => $conversation->id,
                'kind' => $kind,
                'status' => 'asked',
                'requested_by' => $actor,
                'payload' => $payload === [] ? null : $payload,
                'total' => (string) $order->total,
                'discount' => $discount,
                'currency' => $currency !== '' ? strtoupper($currency) : null,
                'expires_at' => now()->addHours(OrderActions::ASK_HOURS),
            ]);
            $number = self::number($order);
            $question = OrderActions::question($action, $number);
            $result = $this->chat->say($conversation, $question['text'], $question['interactive'], self::key($action, $actor), $actor);
            if ($result->status !== 'queued') {
                $reason = str_contains((string) $result->reason, 'window') ? 'window' : 'send';
                $action->forceFill(['status' => 'failed', 'reason' => $reason, 'payload' => null])->save();
                throw new OrderActionRefused($reason, OrderActions::blockedMessage($reason));
            }
            $action->forceFill(['message_id' => $result->messageId])->save();
        } finally {
            $lock->release();
        }

        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'order_action', $actor, self::eventData($action, $number));
        if (! in_array($actor, ['ai', 'auto'], true)) {
            $this->audit->handle('order.action_requested', $action, [
                'order' => $order->publicId(), 'number' => $number, 'kind' => $kind, 'conversation' => $conversation->publicId(),
            ], $workspace->id, null, $actor);
        }
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'order_action', $conversation->assignee_id));

        return $action;
    }

    /** La pregunta abierta de ese tipo para ese pedido (sin vencer), si la hay. */
    public static function open(Order $order, string $kind): ?OrderAction
    {
        return OrderAction::query()->where('order_id', $order->id)->where('kind', $kind)
            ->whereIn('status', OrderActions::OPEN)
            ->where(fn ($q) => $q->where('status', 'link_sent')->orWhere('expires_at', '>', now()))
            ->latest('created_at')->first();
    }

    public static function number(Order $order): string
    {
        return (string) ($order->getAttribute('number') ?? $order->external_id);
    }

    /** La clave del mensaje: la del equipo cuenta como respuesta de una persona; la del agente y la automática, no. */
    public static function key(OrderAction $action, string $actor, string $suffix = ''): string
    {
        $base = match ($actor) {
            'ai' => 'agent:order:'.$action->id,
            'auto', 'contact' => OrderActions::AUTO_KEY.$action->id,
            default => 'oac:'.$action->id,
        };

        return $suffix === '' ? $base : $base.':'.$suffix;
    }

    /** @return array<string, string> */
    public static function eventData(OrderAction $action, string $number): array
    {
        return array_filter([
            'action' => $action->publicId(),
            'kind' => $action->kind,
            'status' => $action->status,
            'number' => $number,
            'reason' => $action->reason,
        ], fn ($v) => is_string($v) && $v !== '');
    }
}
