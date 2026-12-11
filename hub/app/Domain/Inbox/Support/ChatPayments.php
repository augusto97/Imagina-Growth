<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Commerce\Models\Order;
use App\Domain\Inbox\Actions\RecordPaymentReceipt;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;

/**
 * **La** regla de «Confirmar pago» en el chat (0.32.0, revisión de módulos C4): qué pedido se puede dar por pagado desde
 * el chat (sin pagar, en espera o pendiente, y no de contraentrega, que se cobra al entregar), cuándo el sitio no lo deja
 * (`plugin_old`: un plugin anterior a `PluginRelease::CHAT_PAYMENTS`; `site_off`: el sitio no está conectado) y qué
 * comprobante del chat acompaña la nota del pedido. La usan el panel del chat (`InboxQuery::panel`) y
 * `ConfirmChatPayment`; la IA nunca confirma un pago (`PaymentClaims`).
 */
final class ChatPayments
{
    /** Los estados de WooCommerce de un pedido que espera su pago (transferencia, consignación, PSE pendiente…). */
    public const STATUSES = ['on-hold', 'pending'];

    /** Cuántos días atrás se busca el último comprobante del chat si no se eligió uno. */
    public const RECEIPT_DAYS = 7;

    public static function confirmable(Order $order): bool
    {
        return ! $order->is_paid && ! $order->is_cod && in_array($order->status, self::STATUSES, true);
    }

    /** @return 'site_off'|'plugin_old'|null por qué el sitio de ese pedido no deja confirmarlo (null: sí deja) */
    public static function blocked(?Site $site): ?string
    {
        if ($site === null || ! $site->isActive()) {
            return 'site_off';
        }

        $version = $site->getAttribute('plugin_version');

        return PluginRelease::older(is_string($version) ? $version : null, PluginRelease::CHAT_PAYMENTS) ? 'plugin_old' : null;
    }

    /** El motivo de `blocked()` en palabras (el botón y la respuesta del hub dicen lo mismo). */
    public static function blockedMessage(string $reason, ?Site $site): string
    {
        return $reason === 'plugin_old'
            ? __('Actualiza el plugin de :site a la :version para confirmar pagos desde el chat.', ['site' => $site !== null ? ($site->name ?: $site->host) : '', 'version' => PluginRelease::CHAT_PAYMENTS])
            : __('El sitio de este pedido no está conectado: confírmalo en WooCommerce.');
    }

    /**
     * El comprobante que acompaña la confirmación: el mensaje elegido (`msg_…`, de este chat) o el último que la IA leyó
     * como comprobante en los últimos `RECEIPT_DAYS` días. Null si no hay.
     *
     * @return array{message: string, amount: string|null, bank: string|null, reference: string|null}|null
     */
    public static function receipt(Conversation $conversation, Workspace $workspace, ?string $messageId = null): ?array
    {
        $message = null;
        if ($messageId !== null && $messageId !== '') {
            $id = PrefixedId::decode(Message::ID_PREFIX, $messageId);
            $message = $id !== null ? Message::query()->whereKey($id)->where('conversation_id', $conversation->id)->where('direction', 'in')->first() : null;
        }
        if ($message === null) {
            $event = ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'payment_receipt')
                ->where('created_at', '>=', now()->subDays(self::RECEIPT_DAYS))->orderByDesc('id')->first();
            $ref = is_string($event?->data['message'] ?? null) ? (string) $event->data['message'] : null;
            $id = $ref !== null ? PrefixedId::decode(Message::ID_PREFIX, $ref) : null;
            $message = $id !== null ? Message::query()->whereKey($id)->where('conversation_id', $conversation->id)->first() : null;
        }
        if ($message === null) {
            return null;
        }
        $vision = MediaUnderstanding::state($message, MediaUnderstanding::VISION);
        if (($vision['status'] ?? null) !== 'done' || ($vision['kind'] ?? null) !== 'payment_receipt') {
            return null;
        }
        $receipt = is_array($vision['receipt'] ?? null) ? $vision['receipt'] : [];

        return [
            'message' => $message->publicId(),
            'amount' => RecordPaymentReceipt::amountLabel($receipt, $workspace),
            'bank' => is_string($receipt['bank'] ?? null) && $receipt['bank'] !== '' ? $receipt['bank'] : null,
            'reference' => is_string($receipt['reference'] ?? null) && $receipt['reference'] !== '' ? $receipt['reference'] : null,
        ];
    }

    /**
     * La nota privada del pedido en WooCommerce: «Pago confirmado desde el chat por Laura · comprobante: $ 85.000 ·
     * Bancolombia · ref. M123».
     *
     * @param  array{amount: string|null, bank: string|null, reference: string|null}|null  $receipt
     */
    public static function note(string $name, ?array $receipt): string
    {
        $note = (string) __('Pago confirmado desde el chat por :name', ['name' => $name]);
        if ($receipt === null) {
            return $note;
        }
        $parts = array_values(array_filter([
            $receipt['amount'],
            $receipt['bank'],
            $receipt['reference'] !== null ? (string) __('ref. :ref', ['ref' => $receipt['reference']]) : null,
        ]));

        return $note.' · '.($parts !== [] ? __('comprobante: :detail', ['detail' => implode(' · ', $parts)]) : __('con el comprobante del chat'));
    }

    /** El mensaje de fábrica al cliente («Recibimos tu pago»), que se puede cambiar antes de enviar. */
    public static function defaultMessage(string $number): string
    {
        return (string) __('¡Recibimos tu pago del pedido #:number! Ya lo estamos preparando. Gracias por tu compra.', ['number' => $number]);
    }
}
