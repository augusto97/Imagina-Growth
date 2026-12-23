<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Actions\ConfirmChatPayment;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Support\ChatPaymentRefused;
use App\Domain\Inbox\Support\NotYet;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «Confirmar pago» en el chat (0.32.0, revisión de módulos C4). Puede quien atiende el chat (`InboxAccess`: `useInbox`
 * y, si no ve todo, solo sus chats).
 */
final class ChatPaymentController
{
    public function __construct(private readonly InboxAccess $access) {}

    /** POST inbox/conversations/{id}/confirm-payment {order_id, notify?, message?, receipt_message_id?} */
    public function confirm(Request $request, string $conversation, ConfirmChatPayment $confirm): JsonResponse
    {
        $c = $this->access->find($request, $conversation);
        $data = $request->validate([
            'order_id' => ['required', 'string', 'max:40'],
            'notify' => ['sometimes', 'boolean'],
            'message' => ['nullable', 'string', 'max:1000'],
            'receipt_message_id' => ['nullable', 'string', 'max:40'],
        ]);
        try {
            $result = $confirm->handle($c, [
                'order_id' => (string) $data['order_id'],
                'notify' => (bool) ($data['notify'] ?? false),
                'message' => $data['message'] ?? null,
                'receipt_message_id' => $data['receipt_message_id'] ?? null,
            ], InboxAccess::userId($request));
        } catch (ChatPaymentRefused $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], $e->status);
        }
        $notice = $result['notice'];
        if ($notice !== null) {
            $notice['message'] = match ($notice['status']) {
                DispatchResult::QUEUED, DispatchResult::DUPLICATE => null,
                DispatchResult::DEFERRED => __('El aviso al cliente todavía no sale.').' '.NotYet::message(app(CurrentWorkspace::class)->get(), $notice['reason'], $notice['until']),
                default => $notice['reason'] === 'invalid'
                    ? __('No se pudo armar el aviso al cliente.')
                    : InboxController::denied((string) $notice['reason'], ChannelAccount::query()->find($c->channel_account_id)?->channel),
            };
        }

        return response()->json(['data' => ['status' => $result['status'], 'order' => $result['order'], 'notice' => $notice]]);
    }
}
