<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Actions;

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderAction;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Commerce\Support\OrderChat;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Sites\Actions\SendSiteCommand;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCommandRejected;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\Pii;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * El cliente respondió la pregunta de su pedido (0.48.0, `OrderActions`) o se le acabó el tiempo.
 *
 * - «Sí»: el sitio lo hace con su comando firmado (api-connector.md §6): `order.cancel`, `order.update_address` u
 *   `order.prepay_offer`, que vuelve a revisar que el pedido no se haya despachado. Al cliente le llega lo que pasó (el
 *   enlace de pago en el pago anticipado, que queda `link_sent` hasta que paga o vence) y la acción termina `done`.
 * - «No»: queda `declined` y no se toca nada.
 * - Si la tienda dice que no (ya se despachó, ya se pagó…) la acción queda `failed`, el cliente sabe que alguien del
 *   equipo le escribe y el equipo recibe el aviso `order.action_failed` con el chat esperando una respuesta.
 *
 * Una respuesta se atiende una vez (candado por pedido y estado `asked`); los mensajes van con claves fijas por acción.
 */
final class RunOrderAction
{
    private const LOCK_SECONDS = 60;

    public function __construct(
        private readonly SendSiteCommand $site,
        private readonly OrderChat $chat,
        private readonly RecordAuditLog $audit,
    ) {}

    /** @return string el estado en el que quedó la acción */
    public function answer(OrderAction $action, bool $yes): string
    {
        $lock = Cache::lock('ws:'.$action->workspace_id.':oac:'.$action->order_id, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return $action->status;
        }
        try {
            $action->refresh();
            $order = Order::query()->find($action->order_id);
            $conversation = $action->conversation_id !== null ? Conversation::query()->find($action->conversation_id) : null;
            if ($action->status !== 'asked' || $order === null || $conversation === null) {
                return $action->status;
            }
            $number = RequestOrderAction::number($order);
            if ($action->expires_at !== null && $action->expires_at->isPast()) {
                $this->finish($action, $conversation, $number, 'expired');
                $this->chat->say($conversation, __('Esa confirmación ya venció. Si todavía lo necesitas, escríbenos y lo revisamos.'), null, RequestOrderAction::key($action, 'auto', 'late'), 'auto');

                return 'expired';
            }
            $action->answered_at = now();
            if (! $yes) {
                $this->finish($action, $conversation, $number, 'declined');
                $this->chat->say($conversation, match ($action->kind) {
                    'prepay' => __('Listo, tu pedido #:number sigue contraentrega: lo pagas cuando te llegue.', ['number' => $number]),
                    default => __('Listo, no cambiamos nada de tu pedido #:number.', ['number' => $number]),
                }, null, RequestOrderAction::key($action, 'auto', 'no'), 'auto');

                return 'declined';
            }

            return $this->run($action, $order, $conversation, $number);
        } finally {
            $lock->release();
        }
    }

    /**
     * El cliente tocó «Cancelar pedido» en la plantilla de la contraentrega (flujo 6): es la confirmación misma, sin
     * otra pregunta. Crea la acción ya respondida y la corre.
     */
    public function cancelFromTemplate(Conversation $conversation, Order $order): string
    {
        $site = Site::query()->find($order->site_id);
        if (OrderActions::blocked($order, $site, 'cancel') !== null || $conversation->contact_id === null) {
            return 'skipped';
        }
        $lock = Cache::lock('ws:'.$order->workspace_id.':oac:'.$order->id, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return 'busy';
        }
        try {
            $done = OrderAction::query()->where('order_id', $order->id)->where('kind', 'cancel')
                ->whereIn('status', ['asked', 'done'])->where('requested_by', 'auto')->exists();
            if ($done) {
                return 'already';
            }
            $action = OrderAction::query()->create([
                'workspace_id' => $order->workspace_id, 'order_id' => $order->id, 'contact_id' => $conversation->contact_id,
                'conversation_id' => $conversation->id, 'kind' => 'cancel', 'status' => 'asked', 'requested_by' => 'auto',
                'total' => (string) $order->total, 'currency' => $order->getAttribute('currency') !== null ? strtoupper((string) $order->getAttribute('currency')) : null,
                'expires_at' => now()->addHours(OrderActions::ASK_HOURS), 'answered_at' => now(),
            ]);

            return $this->run($action, $order, $conversation, RequestOrderAction::number($order));
        } finally {
            $lock->release();
        }
    }

    /** El pedido pagado cierra su pago anticipado (`order.paid` de la ingesta). */
    public function paid(Order $order): void
    {
        $open = OrderAction::query()->where('order_id', $order->id)->where('kind', 'prepay')->where('status', 'link_sent')->get();
        foreach ($open as $action) {
            $conversation = $action->conversation_id !== null ? Conversation::query()->find($action->conversation_id) : null;
            $action->done_at = now();
            if ($conversation !== null) {
                $this->finish($action, $conversation, RequestOrderAction::number($order), 'paid');
            } else {
                $action->forceFill(['status' => 'paid', 'payload' => null])->save();
            }
        }
    }

    /**
     * El enlace del pago anticipado venció sin pago: el pedido vuelve a contraentrega en la tienda
     * (`order.prepay_revert`, que no toca un pedido que ya se pagó).
     */
    public function revert(OrderAction $action): string
    {
        $order = Order::query()->find($action->order_id);
        $site = $order !== null ? Site::query()->find($order->site_id) : null;
        $conversation = $action->conversation_id !== null ? Conversation::query()->find($action->conversation_id) : null;
        if ($order === null || $site === null || ! $site->isActive()) {
            $action->forceFill(['status' => 'failed', 'reason' => 'site_off', 'payload' => null])->save();

            return 'failed';
        }
        try {
            $data = $this->site->handle($site, 'order.prepay_revert', ['order_id' => $order->external_id]);
        } catch (RuntimeException $e) {
            // Se reintenta en la siguiente vuelta; pasado un día, queda en el equipo.
            if ($action->expires_at !== null && $action->expires_at->lt(now()->subDay())) {
                $action->forceFill(['status' => 'failed', 'reason' => 'revert', 'payload' => null])->save();
            }
            Log::warning('igr.orders.prepay_revert_failed', ['action' => $action->publicId(), 'error' => Pii::maskString(mb_substr($e->getMessage(), 0, 300))]);

            return 'retry';
        }
        $status = ($data['already_paid'] ?? false) === true ? 'paid' : 'reverted';
        $number = RequestOrderAction::number($order);
        if ($status === 'reverted') {
            $order->forceFill(['total' => is_numeric($data['total'] ?? null) ? (string) $data['total'] : $order->total])->save();
        }
        if ($conversation !== null) {
            $this->finish($action, $conversation, $number, $status);
            if ($status === 'reverted') {
                $this->chat->say($conversation, __('El enlace de pago de tu pedido #:number venció: el pedido sigue contraentrega y lo pagas cuando te llegue.', ['number' => $number]), null, RequestOrderAction::key($action, 'auto', 'reverted'), 'auto');
            }
        } else {
            $action->forceFill(['status' => $status, 'payload' => null])->save();
        }

        return $status;
    }

    private function run(OrderAction $action, Order $order, Conversation $conversation, string $number): string
    {
        $site = Site::query()->find($order->site_id);
        $blocked = OrderActions::blocked($order, $site, $action->kind);
        if ($blocked !== null || $site === null) {
            return $this->failed($action, $conversation, $number, $blocked ?? 'site_off');
        }
        $payload = (array) ($action->payload ?? []);
        $by = match ($action->requested_by) {
            'ai' => __('el agente con IA'),
            'auto' => __('la confirmación de la contraentrega'),
            default => __('el equipo'),
        };
        $note = __('Confirmado por el cliente en el chat (lo pidió :by).', ['by' => $by]);
        try {
            $data = match ($action->kind) {
                'cancel' => $this->site->handle($site, 'order.cancel', ['order_id' => $order->external_id, 'reason' => $note]),
                'address' => $this->site->handle($site, 'order.update_address', ['order_id' => $order->external_id, 'address' => $payload['address'] ?? [], 'note' => $note]),
                default => $this->site->handle($site, 'order.prepay_offer', [
                    'order_id' => $order->external_id,
                    'discount_type' => (string) ($payload['discount_type'] ?? 'none'),
                    'discount_value' => (string) ($payload['discount_value'] ?? '0'),
                    'label' => __('Descuento por pagar ahora'),
                    'note' => $note,
                ]),
            };
        } catch (SiteCommandRejected $e) {
            return $this->failed($action, $conversation, $number, mb_substr($e->errorCode ?? 'site_error', 0, 64));
        } catch (RuntimeException) {
            return $this->failed($action, $conversation, $number, 'site_error');
        }

        if ($action->kind === 'prepay') {
            $url = is_string($data['url'] ?? null) && str_starts_with((string) $data['url'], 'https://') ? (string) $data['url'] : null;
            if ($url === null) {
                return $this->failed($action, $conversation, $number, 'no_url');
            }
            $currency = (string) ($action->currency ?? '');
            $total = is_numeric($data['total'] ?? null) ? (string) $data['total'] : (string) $order->total;
            $discount = is_numeric($data['discount'] ?? null) ? (string) $data['discount'] : (string) ($action->discount ?? '0');
            $hours = (int) ($payload['hours'] ?? OrderActions::DEFAULTS['prepay']['hours']);
            $action->forceFill(['discount' => $discount, 'expires_at' => now()->addHours($hours)]);
            $order->forceFill(['total' => $total, 'pay_url' => $url])->save();
            $this->finish($action, $conversation, $number, 'link_sent', keepPayload: true);
            $this->chat->say($conversation, (float) $discount > 0
                ? __('Listo. Paga tu pedido #:number aquí y queda listo para despachar: :url · Total con descuento: :total (te ahorras :discount). El enlace vale por :hours horas; si no alcanzas, sigue contraentrega.', ['number' => $number, 'url' => $url, 'total' => OrderActions::money($total, $currency), 'discount' => OrderActions::money($discount, $currency), 'hours' => $hours])
                : __('Listo. Paga tu pedido #:number aquí y queda listo para despachar: :url · Total: :total. El enlace vale por :hours horas; si no alcanzas, sigue contraentrega.', ['number' => $number, 'url' => $url, 'total' => OrderActions::money($total, $currency), 'hours' => $hours]),
                null, RequestOrderAction::key($action, 'auto', 'link'), 'auto');

            return 'link_sent';
        }

        if ($action->kind === 'cancel') {
            $order->forceFill(['status' => is_string($data['status'] ?? null) && $data['status'] !== '' ? (string) $data['status'] : 'cancelled', 'projected_at' => now()])->save();
            $text = __('Listo, cancelamos tu pedido #:number. Si quieres pedir de nuevo, aquí estamos.', ['number' => $number]);
        } else {
            $text = __('Listo, tu pedido #:number llegará a: :address', ['number' => $number, 'address' => OrderActions::addressLine((array) ($payload['address'] ?? []))]);
        }
        $action->done_at = now();
        $this->finish($action, $conversation, $number, 'done');
        $this->chat->say($conversation, $text, null, RequestOrderAction::key($action, 'auto', 'done'), 'auto');
        $this->audit->handle('order.action_done', $action, [
            'order' => $order->publicId(), 'number' => $number, 'kind' => $action->kind, 'by' => $action->requested_by,
            'already' => ($data['already'] ?? false) === true,
        ], $action->workspace_id, null, null);

        return 'done';
    }

    private function failed(OrderAction $action, Conversation $conversation, string $number, string $reason): string
    {
        $action->reason = $reason;
        $this->finish($action, $conversation, $number, 'failed');
        $this->chat->say($conversation, __('No pudimos hacerlo desde aquí con tu pedido #:number. Alguien del equipo te escribe enseguida.', ['number' => $number]), null, RequestOrderAction::key($action, 'auto', 'failed'), 'auto');
        // El chat espera a una persona: sube en la bandeja, cuenta el tiempo de respuesta y avisa a quien lo tiene (o a su equipo).
        TeamQuestions::waits($conversation);
        $workspace = Workspace::query()->find($action->workspace_id);
        if ($workspace !== null) {
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'order.action_failed', group: 'conversations',
                title: __('No se pudo cambiar el pedido #:number de :name', ['number' => $number, 'name' => ChatPreview::name($conversation)]),
                body: self::failedBody($action->kind, $reason),
                path: 'bandeja/'.$conversation->publicId(),
                dedupe: 'oac-failed:'.$action->id, subjectType: 'conversation', subjectId: $conversation->id,
                userIds: InboxAlerts::targets($workspace, $conversation->assignee_id, $conversation->getAttribute('team_id')),
                contactId: $conversation->contact_id,
            ));
        }

        return 'failed';
    }

    public static function failedBody(string $kind, string $reason): string
    {
        $what = match ($kind) {
            'cancel' => __('El cliente pidió cancelarlo'),
            'address' => __('El cliente confirmó otra dirección'),
            default => __('El cliente quiso pagarlo ya'),
        };
        $why = match ($reason) {
            'shipped' => __('el pedido ya va despachado'),
            'status', 'not_allowed' => __('el pedido ya no se puede cambiar'),
            'paid' => __('el pedido ya está pagado'),
            'not_cod' => __('ya no es contraentrega'),
            'site_off', 'plugin_old' => __('la tienda no está conectada o su plugin está desactualizado'),
            'command_disabled' => __('la tienda apagó esta acción en su plugin de Imagina Growth'),
            default => __('la tienda no lo aceptó'),
        };

        return __(':what, pero :why. Hazlo desde WooCommerce y respóndele en el chat.', ['what' => $what, 'why' => $why]);
    }

    private function finish(OrderAction $action, Conversation $conversation, string $number, string $status, bool $keepPayload = false): void
    {
        $action->status = $status;
        if (! $keepPayload) {
            $action->payload = null;
        }
        $action->save();
        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'order_action', in_array($status, ['declined', 'link_sent', 'done'], true) && $action->answered_at !== null ? 'contact' : 'system', RequestOrderAction::eventData($action, $number));
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'order_action', $conversation->assignee_id));
    }
}
