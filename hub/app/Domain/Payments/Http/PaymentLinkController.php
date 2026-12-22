<?php

declare(strict_types=1);

namespace App\Domain\Payments\Http;

use App\Domain\Bookings\Holds\ReleaseHold;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Http\InboxController;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Queries\ContactChats;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Actions\CreatePaymentLink;
use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\Gateways;
use App\Domain\Payments\Support\PaymentLinks;
use App\Domain\Services\Leads\Http\LeadController;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Ids\PrefixedId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Enlaces de pago o anticipo (0.51.0) desde el chat («Cobrar» en la bandeja: se crea y sale enseguida por el chat) y desde
 * el lead (se crea y, si la persona tiene un chat, se puede mandar por ahí; si no, se copia). Quien atiende el chat
 * (`InboxAccess`) o quien puede abrir el lead (`ws.useLeads`, el rol agente solo los suyos) cobra; anular un enlace es de
 * quien lo creó o de quien ve todos los contactos.
 */
final class PaymentLinkController
{
    public function __construct(private readonly InboxAccess $access, private readonly ContactChats $chats) {}

    /** POST inbox/conversations/{conversation}/payment-links {kind, concept, amount, hours?, account_id?, client_id} */
    public function fromChat(Request $request, string $conversation, CreatePaymentLink $create, SendInboxMessage $send): JsonResponse
    {
        $c = $this->access->find($request, $conversation);
        $data = $request->validate(self::rules() + ['client_id' => ['required', 'uuid']]);
        $contact = Contact::query()->find($c->contact_id) ?? abort(404);
        $userId = InboxAccess::userId($request);
        $link = $create->handle($contact, $c, null, $data, 'inbox', $userId);

        return $this->send($c, $link, (string) $data['client_id'], $userId, $send, 201);
    }

    /** POST leads/{lead}/payment-links {kind, concept, amount, hours?, account_id?, send?, client_id?} */
    public function fromLead(Request $request, string $lead, CreatePaymentLink $create, SendInboxMessage $send): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $userId = (string) $request->user()?->getAuthIdentifier();
        $model = Lead::findByPublicId($lead);
        if ($model === null || ! LeadController::canOpen($model, $userId)) {
            abort(404);
        }
        $data = $request->validate(self::rules() + ['send' => ['sometimes', 'boolean'], 'client_id' => ['required_if:send,true', 'nullable', 'uuid']]);
        $contact = Contact::query()->find($model->contact_id) ?? abort(404);
        $chat = $this->visibleChat($contact);
        $link = $create->handle($contact, $chat, $model, $data, 'lead', $userId);
        if (($data['send'] ?? false) === true && $chat !== null) {
            return $this->send($chat, $link, (string) $data['client_id'], $userId, $send, 201);
        }

        return response()->json(['link' => PaymentLinks::present($link), 'links' => PaymentLinks::forContact($contact)], 201);
    }

    /** POST payments/links/{link}/cancel */
    public function cancel(Request $request, string $link, Gateways $gateways, RecordAuditLog $audit, ReleaseHold $release): JsonResponse
    {
        $userId = (string) $request->user()?->getAuthIdentifier();
        $model = PaymentLink::findByPublicId($link);
        if ($model === null || (! Gate::allows('ws.viewAllContacts') && $model->created_by !== $userId)) {
            abort(404);
        }
        if ($model->status !== 'pending') {
            return response()->json(['message' => __('Ese enlace ya no está pendiente.')], 422);
        }
        $account = PaymentAccount::query()->find($model->payment_account_id);
        if ($account !== null) {
            try {
                $gateways->for($account->provider)->cancel($account, $model);
            } catch (PaymentGatewayException) {
                // Se anula aquí igual: si lo pagan, el pago se registra (SettlePaymentLink).
            }
        }
        $model->forceFill(['status' => 'cancelled'])->save();
        $audit->handle('payments.link_cancelled', $model, ['link' => $model->publicId(), 'provider' => $model->provider], $model->workspace_id, null, $userId);
        // El enlace de una hora apartada (0.79.0): sin cómo pagarla, se suelta. Si algo falla, se suelta sola al vencer.
        $hold = $model->booking_id !== null ? BookingHold::query()->find($model->booking_id) : null;
        if ($hold !== null) {
            rescue(fn () => $release->handle($hold, 'team', $userId));
        }
        $contact = Contact::query()->find($model->contact_id);

        return response()->json(['link' => PaymentLinks::present($model), 'links' => $contact !== null ? PaymentLinks::forContact($contact) : []]);
    }

    /** Manda el enlace por el chat; la respuesta trae el resultado del envío como el de la bandeja. */
    private function send(Conversation $c, PaymentLink $link, string $clientId, string $userId, SendInboxMessage $send, int $created): JsonResponse
    {
        try {
            $result = $send->handle($c, ['type' => 'charge', 'payment_link_id' => $link->publicId(), 'client_id' => $clientId], $userId);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'link' => PaymentLinks::present($link)], 422);
        }
        $messageId = $result['message_id'] !== null ? PrefixedId::decode(Message::ID_PREFIX, $result['message_id']) : null;
        if ($messageId !== null) {
            $link->forceFill(['message_id' => $messageId])->save();
        }
        $contact = Contact::query()->find($link->contact_id);
        $body = $result + ['link' => PaymentLinks::present($link), 'links' => $contact !== null ? PaymentLinks::forContact($contact) : []];

        return match ($result['status']) {
            DispatchResult::QUEUED, DispatchResult::DUPLICATE => response()->json($body, $result['status'] === DispatchResult::QUEUED ? $created : 200),
            DispatchResult::DEFERRED => response()->json($body + ['message' => __('Por la hora legal del contacto, el mensaje no se puede enviar ahora. El enlace quedó creado: cópialo o mándalo después de :at.', ['at' => (string) $result['until']])], 409),
            default => response()->json($body + ['message' => InboxController::denied((string) $result['reason'], ChannelAccount::query()->find($c->channel_account_id)?->channel)], 422),
        };
    }

    /** El chat más reciente de la persona que quien cobra puede abrir (los permisos de la bandeja); null si no hay. */
    private function visibleChat(Contact $contact): ?Conversation
    {
        $chat = $this->chats->forViewer([(string) $contact->id])[(string) $contact->id] ?? null;
        $id = is_array($chat) && is_string($chat['conversation_id'] ?? null) ? $chat['conversation_id'] : null;

        return $id !== null ? Conversation::findByPublicId($id) : null;
    }

    /** @return array<string, list<mixed>> */
    private static function rules(): array
    {
        return [
            'kind' => ['sometimes', Rule::in(PaymentLink::KINDS)],
            'concept' => ['required', 'string', 'max:120'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:'.CreatePaymentLink::MAX_AMOUNT],
            'hours' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.CreatePaymentLink::MAX_HOURS],
            'account_id' => ['sometimes', 'nullable', 'string', 'max:40'],
        ];
    }
}
