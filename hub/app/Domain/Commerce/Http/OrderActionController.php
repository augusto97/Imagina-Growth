<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Http;

use App\Domain\Commerce\Actions\RequestOrderAction;
use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderAction;
use App\Domain\Commerce\Queries\OrderActionStats;
use App\Domain\Commerce\Support\OrderActionRefused;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Recommendations\Queries\OnsiteCommerceStats;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Pedidos desde el chat (0.48.0): pedirle al cliente que confirme cancelar, cambiar la dirección o pagar ya, retirar la
 * pregunta, y los ajustes del negocio (`settings.orders`) con sus cifras. Pedir y retirar: quien atiende el chat
 * (`InboxAccess`); los ajustes: `ws.manageInbox`; verlos, `ws.useInbox`.
 */
final class OrderActionController
{
    public function __construct(private readonly InboxAccess $access, private readonly CurrentWorkspace $current) {}

    /** POST inbox/conversations/{id}/order-actions {order_id, kind, address?} */
    public function store(Request $request, string $conversation, RequestOrderAction $request_): JsonResponse
    {
        $c = $this->access->find($request, $conversation);
        $data = $request->validate([
            'order_id' => ['required', 'string', 'max:40'],
            'kind' => ['required', 'string', 'in:'.implode(',', OrderActions::KINDS)],
            'address' => ['required_if:kind,address', 'array'],
            'address.address_1' => ['required_if:kind,address', 'string', 'max:200'],
            'address.address_2' => ['nullable', 'string', 'max:200'],
            'address.city' => ['required_if:kind,address', 'string', 'max:100'],
            'address.state' => ['nullable', 'string', 'max:100'],
            'address.postcode' => ['nullable', 'string', 'max:20'],
        ]);
        try {
            $order = RequestOrderAction::orderOf($c, (string) $data['order_id']);
            $action = $request_->handle($c, $order, (string) $data['kind'], is_array($data['address'] ?? null) ? $data['address'] : null, InboxAccess::userId($request));
        } catch (OrderActionRefused $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], $e->status);
        }

        return response()->json(['data' => self::present($action)], 201);
    }

    /** DELETE inbox/conversations/{id}/order-actions/{oac}: retira una pregunta que el cliente no ha respondido. */
    public function withdraw(Request $request, string $conversation, string $action): JsonResponse
    {
        $c = $this->access->find($request, $conversation);
        $id = PrefixedId::decode(OrderAction::ID_PREFIX, $action);
        $row = $id !== null ? OrderAction::query()->whereKey($id)->where('conversation_id', $c->id)->first() : null;
        abort_if($row === null, 404);
        $updated = OrderAction::query()->whereKey($row->id)->where('status', 'asked')->update(['status' => 'withdrawn', 'payload' => null]);
        if ($updated === 0) {
            return response()->json(['message' => __('El cliente ya respondió o la pregunta venció.'), 'reason' => 'answered'], 409);
        }
        $row->status = 'withdrawn';
        $order = Order::query()->whereKey($row->order_id)->first();
        ConversationEvent::record($c->workspace_id, $c->id, 'order_action', InboxAccess::userId($request),
            RequestOrderAction::eventData($row, $order !== null ? RequestOrderAction::number($order) : ''));
        event(new InboxUpdated($c->workspace_id, $c->publicId(), 'order_action', $c->assignee_id));

        return response()->json(['data' => self::present($row)]);
    }

    /** GET inbox/orders: los ajustes, las cifras de 30 días y los sitios con un plugin anterior a la 0.1.16. */
    public function settings(): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        return response()->json(['data' => $this->data()]);
    }

    /** PUT inbox/orders {prepay: {enabled, discount_type, discount_value, hours}, cod_cancel} */
    public function save(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate([
            'prepay.enabled' => ['required', 'boolean'],
            'prepay.discount_type' => ['required', 'string', 'in:percent,fixed,none'],
            'prepay.discount_value' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'prepay.hours' => ['required', 'integer', 'min:'.OrderActions::HOURS_MIN, 'max:'.OrderActions::HOURS_MAX],
            'cod_cancel' => ['required', 'boolean'],
        ]);
        if ($data['prepay']['discount_type'] === 'percent' && (float) $data['prepay']['discount_value'] > OrderActions::PERCENT_MAX) {
            return response()->json(['message' => __('El descuento puede ser hasta del :max %.', ['max' => OrderActions::PERCENT_MAX]), 'errors' => ['prepay.discount_value' => [__('El descuento puede ser hasta del :max %.', ['max' => OrderActions::PERCENT_MAX])]]], 422);
        }
        $value = OrderActions::normalize($data);
        $ws = $this->current->get();
        $settings = (array) ($ws->settings ?? []);
        $settings['orders'] = $value;
        $ws->forceFill(['settings' => $settings])->save();
        $audit->handle('inbox.orders_saved', $ws, [
            'prepay' => $value['prepay']['enabled'], 'discount_type' => $value['prepay']['discount_type'],
            'discount_value' => $value['prepay']['discount_value'], 'hours' => $value['prepay']['hours'], 'cod_cancel' => $value['cod_cancel'],
        ], $ws->id, null, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => $this->data()]);
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        $ws = $this->current->get();

        return [
            'settings' => OrderActions::settings($ws),
            'limits' => ['percent_max' => OrderActions::PERCENT_MAX, 'hours_min' => OrderActions::HOURS_MIN, 'hours_max' => OrderActions::HOURS_MAX],
            'stats' => OrderActionStats::for($ws->id),
            'plugin' => OnsiteCommerceStats::plugin(PluginRelease::ORDER_ACTIONS),
        ];
    }

    /** @return array<string, mixed> */
    public static function present(OrderAction $action): array
    {
        return [
            'id' => $action->publicId(),
            'kind' => $action->kind,
            'status' => $action->status,
            'requested_by' => in_array($action->requested_by, ['ai', 'auto'], true) ? $action->requested_by : 'team',
            'discount' => $action->discount,
            'currency' => $action->currency,
            'expires_at' => $action->expires_at?->toIso8601String(),
            'created_at' => $action->created_at?->toIso8601String(),
        ];
    }
}
