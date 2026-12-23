<?php

declare(strict_types=1);

namespace App\Domain\Payments\Http;

use App\Domain\Bookings\Holds\ReleaseHold;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Payments\Actions\CreatePaymentLink;
use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\ChargeByChat;
use App\Domain\Payments\Support\Gateways;
use App\Domain\Payments\Support\PaymentLinks;
use App\Domain\Services\Leads\Http\LeadController;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Enlaces de pago o anticipo (0.51.0) desde el chat («Cobrar» en la bandeja: se crea y sale enseguida por el chat) y desde
 * el lead (se crea y, si la persona tiene un chat, se puede mandar por ahí; si no, se copia). Quien atiende el chat
 * (`InboxAccess`) o quien puede abrir el lead (`ws.useLeads`, el rol agente solo los suyos) cobra; anular un enlace es de
 * quien lo creó o de quien ve todos los contactos.
 */
final class PaymentLinkController
{
    public function __construct(private readonly InboxAccess $access, private readonly ChargeByChat $chat) {}

    /** POST inbox/conversations/{conversation}/payment-links {kind, concept, amount, hours?, account_id?, client_id} */
    public function fromChat(Request $request, string $conversation, CreatePaymentLink $create): JsonResponse
    {
        $c = $this->access->find($request, $conversation);
        $data = $request->validate(self::rules() + ['client_id' => ['required', 'uuid']]);
        $contact = Contact::query()->find($c->contact_id) ?? abort(404);
        $userId = InboxAccess::userId($request);
        $link = $create->handle($contact, $c, null, $data, 'inbox', $userId);

        return response()->json(...$this->chat->send($c, $link, (string) $data['client_id'], $userId));
    }

    /** POST leads/{lead}/payment-links {kind, concept, amount, hours?, account_id?, send?, client_id?} */
    public function fromLead(Request $request, string $lead, CreatePaymentLink $create): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $userId = (string) $request->user()?->getAuthIdentifier();
        $model = Lead::findByPublicId($lead);
        if ($model === null || ! LeadController::canOpen($model, $userId)) {
            abort(404);
        }
        $data = $request->validate(self::rules() + ['send' => ['sometimes', 'boolean'], 'client_id' => ['required_if:send,true', 'nullable', 'uuid']]);
        $contact = Contact::query()->find($model->contact_id) ?? abort(404);
        $chat = $this->chat->visibleChat($contact);
        $link = $create->handle($contact, $chat, $model, $data, 'lead', $userId);
        if (($data['send'] ?? false) === true && $chat !== null) {
            return response()->json(...$this->chat->send($chat, $link, (string) $data['client_id'], $userId));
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
