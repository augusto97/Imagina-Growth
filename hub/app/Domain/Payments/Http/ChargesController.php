<?php

declare(strict_types=1);

namespace App\Domain\Payments\Http;

use App\Domain\Bookings\Chat\ChatSlots;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Http\InboxController;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Payments\Actions\RemindPaymentLink;
use App\Domain\Payments\Actions\ReportShortPayment;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Queries\ChargeList;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Csv;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\WorkspaceLocale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * La pantalla «Cobros» (0.81.0, modulos.md M11): la lista de todos los enlaces con sus totales, el archivo para la
 * contadora, «Recordar» y «Ya lo revisé». Cada quien ve lo suyo (`ChargeList`); exportar pide `ws.exportContacts`.
 */
final class ChargesController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly ChargeList $charges) {}

    /** GET payments/links {state?, days?, q?, page?} */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $filters = self::filters($request);
        $page = (int) ($request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:1000']])['page'] ?? 1);

        return response()->json($this->charges->page($this->current->get(), $filters, $page, InboxAccess::userId($request), InboxAccess::seesAll()));
    }

    /** GET payments/links/export {state?, days?, q?} — CSV con los filtros de la pantalla. */
    public function export(Request $request, RecordAuditLog $audit): StreamedResponse
    {
        Gate::authorize('ws.useInbox');
        Gate::authorize('ws.exportContacts');
        $workspace = $this->current->get();
        $filters = self::filters($request);
        $query = $this->charges->filtered($workspace, $filters, InboxAccess::userId($request), InboxAccess::seesAll());
        $audit->handle('payments.links_exported', null, ['count' => (clone $query)->count(), 'state' => $filters['state']], $workspace->id);

        return response()->streamDownload(fn () => $this->current->run($workspace, fn () => WorkspaceLocale::run($workspace, function () use ($workspace, $query): void {
            $this->write($workspace, $query);
        })), 'cobros-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** POST payments/links/{link}/remind — le vuelve a mandar el enlace por su chat; una vez por enlace y por día. */
    public function remind(Request $request, string $link, RemindPaymentLink $remind): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        [$userId, $seesAll] = [InboxAccess::userId($request), InboxAccess::seesAll()];
        $workspace = $this->current->get();
        $model = $this->charges->find($link, $userId, $seesAll) ?? abort(404);
        $chat = $this->charges->chatFor($model, $userId, $seesAll);
        $result = $remind->handle($workspace, $model, $chat, $userId);
        $model->refresh();
        $body = ['data' => $this->charges->present($workspace, [$model], $userId, $seesAll)[0], 'status' => $result->status, 'reason' => $result->reason, 'until' => $result->until?->toIso8601String()];
        if ($result->sent()) {
            return response()->json($body);
        }
        if ($result->status === DispatchResult::DEFERRED && $result->until !== null) {
            $why = $result->reason === PolicyDecision::ACTIVE_CHAT ? __('Está escribiendo por otro chat') : PolicyDecision::label((string) $result->reason);

            return response()->json($body + ['message' => __(':why. Puedes recordárselo desde el :at.', ['why' => $why, 'at' => ChatSlots::when($workspace, $result->until)])], 409);
        }
        $channel = $chat !== null ? ChannelAccount::query()->find($chat->channel_account_id)?->channel : null;

        return response()->json($body + ['message' => match ((string) $result->reason) {
            RemindPaymentLink::TODAY => __('Ya se le recordó hoy: puedes volver a hacerlo mañana.'),
            RemindPaymentLink::IN_PROCESS => __('Su pago está en proceso: espera a que el banco lo confirme.'),
            RemindPaymentLink::PAID_PART => __('Ya pagó una parte: escríbele en el chat para acordar lo que falta.'),
            RemindPaymentLink::NOT_PENDING => __('Ese enlace ya no está pendiente.'),
            RemindPaymentLink::NO_CHAT => __('No tiene un chat que puedas abrir: escríbele por otro medio y pásale el enlace.'),
            // Fuera de las 24 horas y sin permiso de promociones, un recordatorio de pago no sale; una persona sí le puede escribir.
            PolicyDecision::NO_CONSENT => __('Hace más de un día que no escribe y no aceptó mensajes de promoción: no se le puede mandar un recordatorio.'),
            PolicyDecision::OPEN_COMPLAINT => __('Tiene una queja sin resolver: atiéndela en el chat antes de cobrarle.'),
            PolicyDecision::NOT_CUSTOMER => PolicyDecision::label(PolicyDecision::NOT_CUSTOMER),
            default => InboxController::denied((string) $result->reason, $channel),
        }], 422);
    }

    /** POST payments/links/{link}/reviewed — «Ya lo revisé»: sale de «Por revisar»; lo que llegó queda anotado. */
    public function reviewed(Request $request, string $link, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        [$userId, $seesAll] = [InboxAccess::userId($request), InboxAccess::seesAll()];
        $workspace = $this->current->get();
        $model = $this->charges->find($link, $userId, $seesAll) ?? abort(404);
        if ($model->review_reason !== null) {
            $reason = $model->review_reason;
            $model->forceFill(['review_reason' => null])->save();
            $audit->handle('payments.link_reviewed', $model, ['link' => $model->publicId(), 'reason' => $reason], $workspace->id, null, $userId);
        }

        return response()->json(['data' => $this->charges->present($workspace, [$model], $userId, $seesAll)[0]]);
    }

    /** @param Builder<PaymentLink> $query */
    private function write(Workspace $workspace, Builder $query): void
    {
        $out = fopen('php://output', 'wb');
        if ($out === false) {
            return;
        }
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['id', 'creado', 'estado', 'nombre', 'correo', 'telefono', 'concepto', 'tipo', 'valor', 'moneda', 'recibido', 'falta', 'pagado_el', 'medio_de_pago', 'pasarela', 'numero_de_pago', 'vence', 'lo_mando', 'por_revisar', 'devuelto', 'cotizacion'], ',', '"', '');
        $timezone = (string) ($workspace->timezone ?: 'America/Bogota');
        $at = fn ($date): string => $date !== null ? $date->copy()->setTimezone($timezone)->format('Y-m-d H:i') : '';
        $query->reorder()->chunkById(500, function ($links) use ($out, $at): void {
            $people = Contact::query()->whereIn('id', $links->pluck('contact_id')->filter()->unique()->values()->all())->get()->keyBy('id');
            $users = User::query()->whereIn('id', $links->pluck('created_by')->filter()->unique()->values()->all())->pluck('name', 'id')->all();
            $due = ChargeList::due(array_values($links->all()));
            $quotes = SalesQuote::query()->whereIn('id', $links->pluck('sales_quote_id')->filter()->unique()->values()->all())->pluck('number', 'id')->all();
            foreach ($links as $l) {
                /** @var PaymentLink $l */
                $c = $people->get($l->contact_id);
                $by = ChargeList::sentBy($l, $users);
                fputcsv($out, Csv::row([
                    $l->publicId(), $at($l->created_at), self::state($l->overdue() ? 'expired' : $l->status), $c instanceof Contact ? $c->displayName() : '', $c->email ?? '', $c->phone ?? '',
                    $l->concept, match ($l->kind) {
                        'deposit' => __('Anticipo'), PaymentLink::BALANCE => __('Saldo'), default => __('Pago'),
                    }, (string) $l->amount, $l->currency, (string) ($l->paid_amount ?? $l->received_amount ?? ''),
                    $l->received_amount !== null && $l->status !== 'paid' ? ReportShortPayment::missing($l) : '', $at($l->paid_at),
                    $l->payment_method !== null ? PaymentTexts::method($l->payment_method) : '', PaymentTexts::provider($l->provider), $l->provider !== PaymentLink::MANUAL ? ($l->provider_payment_id ?? '') : '', $at($l->expires_at),
                    match ($by['kind']) {
                        'user' => $by['name'] ?? '', 'ai' => __('El agente con IA'), 'api' => __('Otro sistema'), 'booking', 'chat_booking' => $l->package_purchase_id !== null ? __('Compra de un paquete') : __('Reserva de cita'), 'quote' => __('Desde su cotización'), default => '',
                    },
                    match (true) {
                        $l->review_reason === 'short' => __('Pagó menos'),
                        $l->review_reason === 'duplicate' => $l->balance_for !== null ? __('Pagó de más') : __('Pagó dos veces'),
                        // Si se acordó devolver solo una parte (0.85.0), cuánto.
                        isset($due[$l->id]) => (float) $due[$l->id] < (float) ($l->paid_amount ?? $l->amount) ? __('Por devolver :amount', ['amount' => OrderActions::money($due[$l->id], $l->currency)]) : __('Por devolver'),
                        default => '',
                    },
                    // Lo devuelto: todo, o la parte de uno que sigue pagado (0.84.0).
                    (string) ($l->status === 'refunded' ? $l->paid_amount : $l->refunded_amount),
                    // El número de la cotización que paga (0.92.0).
                    (string) ($quotes[$l->sales_quote_id ?? ''] ?? ''),
                ]), ',', '"', '');
            }
        });
        fclose($out);
    }

    private static function state(string $status): string
    {
        return match ($status) {
            'pending' => __('Pendiente'), 'paid' => __('Pagado'), 'expired' => __('Vencido'), 'cancelled' => __('Anulado'), 'refunded' => __('Devuelto'), default => $status,
        };
    }

    /** @return array{state: string, days: int, q: string} */
    private static function filters(Request $request): array
    {
        $data = $request->validate([
            'state' => ['sometimes', Rule::in(ChargeList::STATES)],
            'days' => ['sometimes', 'integer', Rule::in(ChargeList::PERIODS)],
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        return ['state' => (string) ($data['state'] ?? 'pending'), 'days' => (int) ($data['days'] ?? 90), 'q' => (string) ($data['q'] ?? '')];
    }
}
