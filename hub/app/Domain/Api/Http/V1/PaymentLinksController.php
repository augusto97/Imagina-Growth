<?php

declare(strict_types=1);

namespace App\Domain\Api\Http\V1;

use App\Domain\Api\Support\ApiChatSend;
use App\Domain\Api\Support\ApiContext;
use App\Domain\Api\Support\ApiError;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Actions\CreatePaymentLink;
use App\Domain\Payments\Models\PaymentLink;
use App\Support\Ids\PrefixedId;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Enlaces de pago o anticipo (M11, M18) con la cuenta de Mercado Pago o Wompi del negocio, desde otro sistema (0.80.0). Crear
 * un enlace no cobra nada: cobra cuando la persona lo paga.
 */
#[Group('Enlaces de pago', weight: 9)]
final class PaymentLinksController
{
    use Paginates;

    /**
     * Listar enlaces de pago
     *
     * Filtros: `contact_id`, `status` (`pending`, `paid`, `expired`, `cancelled` o `refunded`) y `updated_since`. Requiere
     * `payments:read`.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'contact_id' => ['sometimes', 'string', 'max:40'],
            'status' => ['sometimes', Rule::in(PaymentLink::STATUSES)],
            'updated_since' => ['sometimes', 'date'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = PaymentLink::query();
        if (is_string($contact = $request->query('contact_id'))) {
            $query->where('contact_id', PrefixedId::decode('ct', $contact) ?? '-');
        }
        if (is_string($status = $request->query('status'))) {
            $query->where('status', $status);
        }
        if (($since = $this->since($request, 'updated_since')) !== null) {
            $query->where('updated_at', '>=', $since);
        }
        $pii = ApiContext::can($request, 'contacts:pii');

        return $this->paginate($query, $request, fn (PaymentLink $l) => Presenters::paymentLink($l, $pii));
    }

    /**
     * Ver un enlace de pago
     *
     * Requiere `payments:read`.
     */
    public function show(Request $request, string $link): JsonResponse
    {
        $model = PaymentLink::findByPublicId($link);

        return $model === null ? ApiError::make(404, 'not_found', __('No existe ese enlace de pago.'))
            : new JsonResponse(['data' => Presenters::paymentLink($model, ApiContext::can($request, 'contacts:pii'))]);
    }

    /**
     * Crear un enlace de pago
     *
     * Para un contacto (`contact_id`) o un chat (`conversation_id`), con el concepto y el valor en la moneda de tu cuenta de
     * cobros. `kind` es `payment` o `deposit` (anticipo) y `hours` cuánto dura (72 si no se dice, 720 como máximo). Con
     * `send: true` y un `conversation_id`, el enlace sale también por ese chat (el token necesita además
     * `conversations:write`): si no puede salir, el enlace queda creado y `not_sent` dice por qué. Sin una cuenta de cobros
     * conectada responde 422 `no_payment_account`. Requiere `payments:write`. Acepta `Idempotency-Key`: úsala siempre para no
     * crear el mismo cobro dos veces.
     */
    public function store(Request $request, CreatePaymentLink $create, ApiChatSend $send): JsonResponse
    {
        $data = $request->validate([
            'contact_id' => ['required_without:conversation_id', 'nullable', 'string', 'max:40'],
            'conversation_id' => ['required_if_accepted:send', 'nullable', 'string', 'max:40'],
            'concept' => ['required', 'string', 'max:120'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:'.CreatePaymentLink::MAX_AMOUNT],
            'kind' => ['sometimes', Rule::in(PaymentLink::KINDS)],
            'hours' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.CreatePaymentLink::MAX_HOURS],
            'send' => ['sometimes', 'boolean'],
        ]);
        $sends = (bool) ($data['send'] ?? false);
        if ($sends && ! ApiContext::can($request, 'conversations:write')) {
            return ApiError::make(403, 'forbidden', __('Para mandar el enlace por el chat, el token necesita también conversations:write.'));
        }
        $chat = null;
        if (isset($data['conversation_id'])) {
            $id = PrefixedId::decode(Conversation::ID_PREFIX, (string) $data['conversation_id']);
            $chat = $id !== null ? ContactRelationship::onlyBusiness(Conversation::query())->find($id) : null;
            if ($chat === null) {
                return self::invalid('conversation_id', __('No existe esa conversación.'));
            }
        }
        $contact = isset($data['contact_id']) ? Contact::findByPublicId((string) $data['contact_id']) : Contact::query()->find($chat?->contact_id);
        if ($contact === null) {
            return self::invalid('contact_id', __('No existe ese contacto.'));
        }
        if ($chat !== null && $chat->contact_id !== $contact->id) {
            return self::invalid('conversation_id', __('Esa conversación es de otro contacto.'));
        }
        try {
            $link = $create->handle($contact, $chat, null, ['concept' => (string) $data['concept'], 'amount' => $data['amount'], 'kind' => $data['kind'] ?? 'payment', 'hours' => $data['hours'] ?? null], 'api', null);
        } catch (ValidationException $e) {
            /** @var array<string, list<string>> $errors */
            $errors = $e->errors();

            return isset($errors['account']) ? ApiError::make(422, 'no_payment_account', $errors['account'][0])
                : ApiError::make(422, 'validation_failed', ApiError::defaultMessage(422), $errors);
        }
        $extra = $sends && $chat !== null ? $this->deliver($request, $chat, $link, $send) : [];

        return new JsonResponse(['data' => Presenters::paymentLink($link, ApiContext::can($request, 'contacts:pii'))] + $extra, 201);
    }

    /** @return array{message_id: string}|array{not_sent: array<string, mixed>} el mensaje que salió, o por qué no (el enlace ya existe) */
    private function deliver(Request $request, Conversation $chat, PaymentLink $link, ApiChatSend $send): array
    {
        $sent = $send->handle($request, $chat, ['type' => 'charge', 'payment_link_id' => $link->publicId()]);
        if ($sent instanceof JsonResponse) {
            return ['not_sent' => (array) ($sent->getData(true)['error'] ?? [])];
        }
        $link->forceFill(['message_id' => PrefixedId::decode(Message::ID_PREFIX, $sent['message_id'])])->save();

        return ['message_id' => $sent['message_id']];
    }

    private static function invalid(string $field, string $message): JsonResponse
    {
        return ApiError::make(422, 'validation_failed', ApiError::defaultMessage(422), [$field => [$message]]);
    }
}
