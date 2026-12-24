<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Http\Panel;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Support\ChatAccess;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Actions\CreatePaymentLink;
use App\Domain\Payments\Support\ChargeByChat;
use App\Domain\Payments\Support\PaymentLinks;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Panel\QuoteAccess;
use App\Domain\SalesQuotes\Panel\QuotePresenter;
use App\Domain\SalesQuotes\QuoteCharge;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Cobrar una cotización desde el panel (0.92.0, docs/diseno/venta-en-el-chat.md §2.4): el enlace para pagar el anticipo o lo que falta, por el chat o para
 * copiarlo, y lo que pagaron por fuera. Cuánto toca y cuándo no se puede lo decide `QuoteCharge`.
 */
final class QuoteMoneyController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly QuoteCharge $charge, private readonly ChargeByChat $byChat, private readonly QuotePresenter $show) {}

    /**
     * POST sales-quotes/{quote}/charge {send?, chat?, client_id?} — con `send`, sale por ese chat o, si no se dice, por el de la persona. Repetirlo devuelve el
     * mismo enlace y no lo manda otra vez. Si por el chat no se puede, el enlace queda creado y `message` dice por qué.
     */
    public function charge(Request $request, string $quote): JsonResponse
    {
        $model = QuoteAccess::find($quote);
        $data = $request->validate(['send' => ['sometimes', 'boolean'], 'chat' => ['nullable', 'string', 'max:40'], 'client_id' => ['required_if:send,true', 'nullable', 'uuid']]);
        $user = QuoteAccess::userId();
        $chat = ($data['send'] ?? false) ? $this->chat($request, $model, $data['chat'] ?? null) : null;
        try {
            $link = $this->charge->handle($model, $model->conversation_id !== null || $chat !== null ? 'inbox' : 'lead', $user);
        } catch (QuoteRefused $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 422);
        }
        if ($chat === null) {
            return $this->answer($model, ['link' => PaymentLinks::present($link)] + (($data['send'] ?? false) ? ['message' => __('Esa persona no tiene un chat por dónde mandárselo. Copia el enlace y mándaselo por donde hablen.')] : []), 201);
        }
        [$body, $status] = $this->byChat->send($chat, $link, (string) ($data['client_id'] ?? ''), $user);

        return $this->answer($model, $body, $status);
    }

    /** POST sales-quotes/{quote}/payments {amount, method, note?, client_id} — lo que pagó en efectivo, por transferencia o con datáfono. */
    public function record(Request $request, string $quote): JsonResponse
    {
        $model = QuoteAccess::find($quote);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:'.CreatePaymentLink::MAX_AMOUNT], 'method' => ['required', Rule::in(PaymentTexts::MANUAL_METHODS)],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'], 'client_id' => ['required', 'uuid'],
        ]);
        try {
            $link = $this->charge->record($model, (string) $data['amount'], (string) $data['method'], isset($data['note']) ? (string) $data['note'] : null, QuoteAccess::userId(), (string) $data['client_id']);
        } catch (QuoteRefused $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 422);
        }

        return $this->answer($model, ['link' => PaymentLinks::present($link)], $link->wasRecentlyCreated ? 201 : 200);
    }

    /** El chat por donde sale: el que se está mirando, el de la cotización o el último de esa persona. Siempre uno que quien cobra puede abrir. */
    private function chat(Request $request, SalesQuote $quote, ?string $id): ?Conversation
    {
        if ($id !== null) {
            $chat = app(InboxAccess::class)->find($request, $id);
            abort_unless($chat->contact_id === $quote->contact_id, 404);

            return $chat;
        }
        $own = $quote->conversation_id !== null ? ChatAccess::own(Conversation::query()->whereKey($quote->conversation_id), QuoteAccess::userId(), QuoteAccess::seesAll())->first() : null;
        $contact = $own === null && $quote->contact_id !== null ? Contact::query()->find($quote->contact_id) : null;

        return $own ?? ($contact !== null ? $this->byChat->visibleChat($contact) : null);
    }

    /** @param array<string, mixed> $body */
    private function answer(SalesQuote $quote, array $body, int $status): JsonResponse
    {
        return response()->json($body + ['quote' => $this->show->detail($this->current->get(), QuoteAccess::find($quote->publicId()))], $status);
    }
}
