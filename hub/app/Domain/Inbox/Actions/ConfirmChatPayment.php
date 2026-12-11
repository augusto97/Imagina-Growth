<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Projectors\OrderProjector;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPaymentRefused;
use App\Domain\Inbox\Support\ChatPayments;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Sites\Actions\SendSiteCommand;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * «Confirmar pago» en el chat (0.32.0, revisión de módulos C4): quien atiende el chat vio el comprobante de una
 * transferencia y da por pagado el pedido del cliente. El sitio lo pasa a «procesando» con el comando firmado
 * `order.mark_paid` (api-connector.md §6: solo en espera o pendiente, idempotente, nunca mueve atrás un pedido pagado) y
 * deja la nota «Pago confirmado desde el chat por Laura · comprobante: …»; el `order.paid` llega después por la ingesta
 * de siempre (la proyección local se adelanta para que el panel ya lo diga). Queda el evento `payment_confirmed` en la
 * historia del chat, la auditoría `inbox.payment_confirmed` y, si se pide, el «Recibimos tu pago» como mensaje de
 * servicio por `SendInboxMessage` (sin pausar la IA; con la ventana cerrada el pago queda confirmado y el aviso dice por
 * qué no salió). La IA nunca confirma un pago (`PaymentClaims`): esto solo lo hace una persona.
 */
final class ConfirmChatPayment
{
    /** Cuánto dura el candado por pedido (dos personas no confirman el mismo pago a la vez). */
    private const LOCK_SECONDS = 30;

    public function __construct(
        private readonly SendSiteCommand $site,
        private readonly SendInboxMessage $send,
        private readonly OrderProjector $projector,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  array{order_id: string, notify?: bool, message?: string|null, receipt_message_id?: string|null}  $input
     * @return array{status: 'confirmed'|'already', order: array{id: string, number: string, status: string}, notice: array{status: string, reason: string|null, until: string|null}|null}
     */
    public function handle(Conversation $conversation, array $input, string $userId): array
    {
        $workspace = Workspace::query()->findOrFail($conversation->workspace_id);
        $order = $this->order($conversation, (string) $input['order_id']);
        $number = (string) ($order->getAttribute('number') ?? $order->external_id);
        if ($order->is_paid) {
            return ['status' => 'already', 'order' => self::orderData($order, $number), 'notice' => null];
        }
        if (! ChatPayments::confirmable($order)) {
            throw new ChatPaymentRefused('not_payable', $order->is_cod
                ? __('Es un pedido de contraentrega: se da por pagado cuando se cobra al entregar.')
                : __('Solo se confirma el pago de un pedido en espera o pendiente de pago.'));
        }
        $site = Site::query()->find($order->site_id);
        $blocked = ChatPayments::blocked($site);
        if ($blocked !== null || $site === null) {
            throw new ChatPaymentRefused($blocked ?? 'site_off', ChatPayments::blockedMessage($blocked ?? 'site_off', $site));
        }

        $lock = Cache::lock('ws:'.$workspace->id.':chatpay:'.$order->id, self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new ChatPaymentRefused('busy', __('Alguien del equipo está confirmando este pago en este momento.'));
        }
        try {
            $receipt = ChatPayments::receipt($conversation, $workspace, is_string($input['receipt_message_id'] ?? null) ? $input['receipt_message_id'] : null);
            $name = (string) (User::query()->find($userId)?->name ?: __('el equipo'));
            try {
                $data = $this->site->handle($site, 'order.mark_paid', [
                    'order_id' => $order->external_id,
                    'note' => mb_substr(ChatPayments::note($name, $receipt), 0, 2000),
                ]);
            } catch (RuntimeException $e) {
                // Lo que dijo la tienda, sin el nombre técnico del comando («El pedido está Completado: …»).
                $said = (string) preg_replace('/^.*?order\.mark_paid \(\d+\): /u', '', $e->getMessage());
                throw new ChatPaymentRefused('site_error', __('La tienda no confirmó el pago: :msg', ['msg' => $said]), 502);
            }
            $already = ($data['already'] ?? false) === true;
            $this->project($order, $site, $data);
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'payment_confirmed', $userId, array_filter([
                'order' => $order->publicId(),
                'number' => $number,
                'receipt' => $receipt['message'] ?? null,
                'already' => $already ?: null,
            ], fn ($v) => $v !== null));
            $this->audit->handle('inbox.payment_confirmed', $order, [
                'conversation' => $conversation->publicId(),
                'number' => $number,
                'status' => $order->status,
                'already' => $already,
                'receipt' => $receipt !== null,
                'notify' => (bool) ($input['notify'] ?? false),
            ], $workspace->id, null, $userId);
        } finally {
            $lock->release();
        }
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'payment', $conversation->assignee_id));

        return [
            'status' => $already ? 'already' : 'confirmed',
            'order' => self::orderData($order, $number),
            'notice' => ($input['notify'] ?? false) === true ? $this->notify($conversation, $order, $number, $input['message'] ?? null, $userId) : null,
        ];
    }

    private function order(Conversation $conversation, string $publicId): Order
    {
        $contact = $conversation->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null;
        $id = PrefixedId::decode(Order::ID_PREFIX, $publicId);
        $order = $id !== null && $contact !== null
            ? Order::query()->whereKey($id)->whereIn('contact_id', ExportContactData::contactIds($contact))->first()
            : null;

        return $order ?? throw new ChatPaymentRefused('not_found', __('Ese pedido no es de este cliente.'), 404);
    }

    /**
     * El panel lo dice ya, sin esperar al `order.paid` de la ingesta (que llega en un minuto y manda). No toca
     * `updated_at` (la fecha de WooCommerce): así la proyección de ese evento no se salta.
     *
     * @param  array<string, mixed>  $data
     */
    private function project(Order $order, Site $site, array $data): void
    {
        $status = is_string($data['status'] ?? null) && $data['status'] !== '' ? $data['status'] : 'processing';
        $order->status = $status;
        $order->is_paid = $this->projector->isPaid($site, $status, (bool) $order->is_cod);
        if ($order->is_paid && $order->paid_at === null) {
            try {
                $order->paid_at = is_string($data['paid_at'] ?? null) && $data['paid_at'] !== '' ? CarbonImmutable::parse($data['paid_at'])->utc() : now();
            } catch (Throwable) {
                $order->paid_at = now();
            }
        }
        $order->projected_at = now();
        $order->save();
        OrderProjector::rememberPayUrl($order, 'order.mark_paid', []);
    }

    /**
     * «Recibimos tu pago» como mensaje de servicio, con la clave del pedido (repetir no lo manda dos veces).
     *
     * @return array{status: string, reason: string|null, until: string|null}
     */
    private function notify(Conversation $conversation, Order $order, string $number, mixed $message, string $userId): array
    {
        $text = is_string($message) && trim($message) !== '' ? trim($message) : ChatPayments::defaultMessage($number);
        try {
            $result = $this->send->handle($conversation, ['type' => 'text', 'text' => $text, 'client_id' => 'paid-'.$order->id, 'keep_ai' => true], $userId);
        } catch (InvalidArgumentException) {
            return ['status' => 'denied', 'reason' => 'invalid', 'until' => null];
        }

        return ['status' => $result['status'], 'reason' => $result['reason'], 'until' => $result['until']];
    }

    /** @return array{id: string, number: string, status: string} */
    private static function orderData(Order $order, string $number): array
    {
        return ['id' => $order->publicId(), 'number' => $number, 'status' => $order->status];
    }
}
