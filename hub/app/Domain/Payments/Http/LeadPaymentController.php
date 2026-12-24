<?php

declare(strict_types=1);

namespace App\Domain\Payments\Http;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Payments\Actions\CreatePaymentLink;
use App\Domain\Payments\Actions\RecordLeadPayment;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentLinks;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Panel\QuoteAccess;
use App\Domain\SalesQuotes\QuoteCharge;
use App\Domain\Services\Leads\Http\LeadController;
use App\Domain\Services\Leads\Models\Lead;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * «Anotar un pago» en un lead y deshacerlo (0.85.0, `RecordLeadPayment`), también el que se anotó en una cotización (0.92.0): quien puede
 * abrir el lead anota lo que pagó en efectivo, por transferencia o con datáfono. Responden igual que un cobro: el pago y los últimos de esa persona.
 */
final class LeadPaymentController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordLeadPayment $record) {}

    /** POST leads/{lead}/payments {amount, method, note?, value?, quote_id?, client_id} — con `quote_id`, es de esa cotización (0.92.0) */
    public function store(Request $request, string $lead, QuoteCharge $quotes): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $userId = self::userId($request);
        $model = $this->lead(Lead::findByPublicId($lead), $userId);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:'.CreatePaymentLink::MAX_AMOUNT], 'method' => ['required', Rule::in(PaymentTexts::MANUAL_METHODS)],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'], 'value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:'.CreatePaymentLink::MAX_AMOUNT], 'client_id' => ['required', 'uuid'],
            'quote_id' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);
        if (isset($data['quote_id'])) {
            return $this->ofQuote($quotes, $model, $data, $userId);
        }
        $link = $this->record->handle($this->current->get(), $model, (string) $data['amount'], (string) $data['method'],
            isset($data['note']) ? (string) $data['note'] : null, $userId, (string) $data['client_id'], isset($data['value']) ? (string) $data['value'] : null);

        return $this->answer($link, $link->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Lo que pagó de una cotización: baja de lo que falta de ella y, si todavía no la había aceptado, pagar es aceptarla.
     *
     * @param  array<string, mixed>  $data
     */
    private function ofQuote(QuoteCharge $quotes, Lead $lead, array $data, string $userId): JsonResponse
    {
        $quote = QuoteAccess::find((string) $data['quote_id']);
        abort_unless($quote->contact_id === $lead->contact_id, 404);
        try {
            $link = $quotes->record($quote, (string) $data['amount'], (string) $data['method'], isset($data['note']) ? (string) $data['note'] : null, $userId, (string) $data['client_id']);
        } catch (QuoteRefused $e) {
            throw ValidationException::withMessages(['quote_id' => $e->getMessage()]);
        }

        return $this->answer($link, $link->wasRecentlyCreated ? 201 : 200);
    }

    /** POST payments/links/{link}/undo — lo que se anotó mal; pasadas 24 horas, solo quien administra los servicios */
    public function undo(Request $request, string $link): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $model = PaymentLink::findByPublicId($link);
        if ($model === null || ! RecordLeadPayment::is($model)) {
            abort(404);
        }
        if ($model->lead_id === null && $model->sales_quote_id !== null) {
            // De una cotización sin lead (0.92.0): quien ve a todos los clientes, o quien lo anotó.
            abort_unless(Gate::allows('ws.viewAllContacts') || $model->created_by === self::userId($request), 404);
        } else {
            $this->lead(Lead::query()->find($model->lead_id), self::userId($request));
        }
        if ($model->status === 'paid' && ! RecordLeadPayment::canUndo($model, false)) {
            Gate::authorize('ws.manageServices');
        }
        $this->record->undo($model, self::userId($request));

        return $this->answer($model->refresh(), 200);
    }

    private function answer(PaymentLink $link, int $status): JsonResponse
    {
        $contact = Contact::query()->find($link->contact_id);

        return response()->json(['link' => PaymentLinks::present($link), 'links' => $contact !== null ? PaymentLinks::forContact($contact) : []], $status);
    }

    private function lead(?Lead $lead, string $userId): Lead
    {
        if ($lead === null || ! LeadController::canOpen($lead, $userId)) {
            abort(404);
        }

        return $lead;
    }

    private static function userId(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
