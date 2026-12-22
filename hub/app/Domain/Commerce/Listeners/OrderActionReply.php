<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Listeners;

use App\Domain\Commerce\Actions\RequestOrderAction;
use App\Domain\Commerce\Actions\RunOrderAction;
use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderAction;
use App\Domain\Commerce\Support\OrderActionRefused;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\ProviderMessages;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * El cliente tocó un botón de su pedido (0.48.0, `OrderActions`), en la cola `default` y fuera del webhook:
 *
 * - `oac:{id}:y|n`: la respuesta a la pregunta del equipo, del agente o del pago anticipado → `RunOrderAction::answer`.
 * - `cod_cancel` (la plantilla de la contraentrega, flujo 6): cancela el pedido en la tienda si el negocio lo deja
 *   (`settings.orders.cod_cancel`, encendido) y el plugin es la 0.1.16 o más nuevo; el flujo sigue avisando al equipo.
 * - `cod_confirm`: con el pago anticipado encendido (`settings.orders.prepay.enabled`), ofrece pagarlo ya con el
 *   descuento del negocio (otra pregunta con dos botones).
 *
 * El pedido de la plantilla sale del mensaje al que responde (el run del flujo que la mandó y su `order_id`); si no se
 * sabe, el último pedido contraentrega sin pagar de esa persona de los últimos `COD_LOOKBACK_DAYS` días. Así sirve también
 * para los flujos ya instalados. Un toque repetido no hace nada dos veces.
 */
final class OrderActionReply implements ShouldQueue
{
    public string $queue = 'default';

    public int $tries = 3;

    public int $timeout = 90;

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly RunOrderAction $run,
        private readonly RequestOrderAction $request,
    ) {}

    public function shouldQueue(InboundMessageReceived $event): bool
    {
        return ! $event->optedOutByKeyword && $event->mayBe();
    }

    public function handle(InboundMessageReceived $event): void
    {
        if (! $this->shouldQueue($event)) {
            return;
        }
        $workspace = Workspace::query()->find($event->workspaceId);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, function () use ($workspace, $event): void {
            $message = Message::query()->find($event->messageId);
            $button = $message !== null ? (((array) $message->payload)['button_payload'] ?? null) : null;
            if ($message === null || ! is_string($button)) {
                return;
            }
            $contact = Contact::query()->find($event->contactId);
            if ($contact === null) {
                return;
            }
            $contactIds = ExportContactData::contactIds($contact);
            $choice = OrderActions::parse($button);
            if ($choice !== null) {
                $action = OrderAction::query()->whereKey($choice['id'])->whereIn('contact_id', $contactIds)->first();
                if ($action !== null) {
                    $this->run->answer($action, $choice['yes']);
                }

                return;
            }
            if (! in_array($button, [OrderActions::COD_CONFIRM, OrderActions::COD_CANCEL], true)) {
                return;
            }
            $conversation = $event->conversationId !== null ? Conversation::query()->find($event->conversationId) : null;
            $settings = OrderActions::settings($workspace);
            $wanted = $button === OrderActions::COD_CANCEL ? $settings['cod_cancel'] : $settings['prepay']['enabled'];
            if ($conversation === null || ! $wanted) {
                return;
            }
            $order = self::codOrder($message, $contactIds);
            if ($order === null) {
                return;
            }
            if ($button === OrderActions::COD_CANCEL) {
                $this->run->cancelFromTemplate($conversation, $order);

                return;
            }
            try {
                $this->request->handle($conversation, $order, 'prepay', null, 'auto');
            } catch (OrderActionRefused) {
                // Ya preguntado, ya pagado o la tienda no está al día: no se ofrece.
            }
        });
    }

    /**
     * El pedido de la plantilla de la contraentrega a la que responde este toque.
     *
     * @param  list<string>  $contactIds
     */
    public static function codOrder(Message $inbound, array $contactIds): ?Order
    {
        $context = ((array) $inbound->payload)['context_id'] ?? null;
        if (is_string($context) && $context !== '') {
            $sent = ProviderMessages::find((string) $inbound->channel_account_id, $context, $inbound->contact_id, ['direction', 'idempotency_key']);
            $key = $sent?->direction === 'out' ? (string) $sent->idempotency_key : '';
            if (preg_match('/^run:([0-9A-Za-z]+):/', $key, $m) === 1) {
                $run = FlowRun::query()->find($m[1]);
                $props = (array) (((array) ($run->context ?? []))['props'] ?? []);
                $order = is_array($props['order'] ?? null) ? $props['order'] : [];
                $external = $order['order_id'] ?? $props['order_id'] ?? null;
                if (is_scalar($external) && (string) $external !== '') {
                    $found = Order::query()->where('external_id', (string) $external)->whereIn('contact_id', $contactIds)->latest('created_at')->first();
                    if ($found !== null) {
                        return $found;
                    }
                }
            }
        }

        return Order::query()->whereIn('contact_id', $contactIds)->where('is_cod', true)->where('is_paid', false)
            ->whereIn('status', OrderActions::CHANGEABLE)
            ->where('created_at', '>=', now()->subDays(OrderActions::COD_LOOKBACK_DAYS))
            ->latest('created_at')->first();
    }
}
