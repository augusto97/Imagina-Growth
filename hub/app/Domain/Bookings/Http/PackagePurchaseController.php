<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http;

use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\PackageNotSellable;
use App\Domain\Bookings\Exceptions\PaymentLinkFailed;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\ManualSale;
use App\Domain\Bookings\Packages\PackageLedger;
use App\Domain\Bookings\Packages\PackagePresenter;
use App\Domain\Bookings\Packages\PurchaseList;
use App\Domain\Bookings\Packages\RefundPackage;
use App\Domain\Bookings\Packages\SellPackage;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Payments\Actions\RemindPaymentLink;
use App\Domain\Payments\Support\ChargeByChat;
use App\Domain\Payments\Support\PaymentLinks;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Money\Decimal;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Vender paquetes y lo ya vendido (0.83.0, docs/diseno/paquetes-sesiones.md §3 y §5). Vende y ve quien puede ver a esa persona y responder
 * chats. Ajustar sesiones, cambiar el vencimiento, devolver una sesión o el paquete, y registrar uno que no se cobró, es de quien
 * administra los servicios.
 */
final class PackagePurchaseController
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly PackagePresenter $present,
        private readonly PackageLedger $ledger,
        private readonly RecordAuditLog $audit,
    ) {}

    /** GET bookings/packages/for/{contact} — los paquetes de esa persona, con los que tiene por pagar; `has_packages`: el negocio tiene alguno para vender */
    public function forContact(string $contact): JsonResponse
    {
        Gate::authorize('ws.useLeads');

        return response()->json(['data' => $this->present->forContact($this->current->get(), ContactAccess::find($contact), withPending: true), 'can_manage' => Gate::allows('ws.manageServices'),
            'has_packages' => BookingPackage::query()->whereNull('archived_at')->exists()]);
    }

    /** POST bookings/packages/{package}/sell {contact, send?, client_id?, conversation?} — el enlace vigente o uno nuevo; con `send`, por su chat (el que diga `conversation` o el más reciente) */
    public function sell(Request $request, string $package, SellPackage $sell, ChargeByChat $chat, InboxAccess $access): JsonResponse
    {
        [$model, $contact] = $this->target($request, $package);
        $data = $request->validate(['send' => ['sometimes', 'boolean'], 'client_id' => ['required_if_accepted:send', 'nullable', 'uuid'], 'conversation' => ['sometimes', 'nullable', 'string', 'max:40']]);
        $userId = self::userId($request);
        $send = (bool) ($data['send'] ?? false);
        $conversation = $send ? (isset($data['conversation']) ? $access->find($request, (string) $data['conversation']) : $chat->visibleChat($contact)) : null;
        abort_if($conversation !== null && $conversation->contact_id !== $contact->id, 404);
        $sale = $this->guarded(fn () => $sell->link($this->current->get(), $model, $contact, $conversation !== null ? 'inbox' : 'booking', $conversation, $userId,
            clientId: isset($data['client_id']) ? (string) $data['client_id'] : null));
        $body = ['data' => $this->row($sale->purchase->refresh(), $contact), 'link' => PaymentLinks::present($sale->link)];
        if (! $send) {
            return response()->json($body, $sale->created ? 201 : 200);
        }
        if ($conversation === null) {
            return response()->json($body + ['reason' => RemindPaymentLink::NO_CHAT, 'message' => __('No tiene un chat que puedas abrir: escríbele por otro medio y pásale el enlace.')], 422);
        }
        if ($sale->link->conversation_id === null) {
            $sale->link->forceFill(['conversation_id' => $conversation->id])->save();
        }
        [$sent, $status] = $chat->send($conversation, $sale->link, (string) $data['client_id'], $userId);

        return response()->json($sent + $body, $status);
    }

    /**
     * POST bookings/packages/{package}/register {contact, amount, method, paid_on?, already_used?, counts?, expires_on?, note?, client_id?} —
     * «Registrar una compra». `counts` sin decir: si la compra es de un día anterior, no cuenta como venta.
     */
    public function register(Request $request, string $package, SellPackage $sell): JsonResponse
    {
        [$model, $contact] = $this->target($request, $package);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0', 'max:999999999'], 'method' => ['required', Rule::in(PaymentTexts::MANUAL_METHODS)],
            'paid_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after:2000-01-01'], 'already_used' => ['sometimes', 'integer', 'min:0', 'max:'.BookingPackage::SESSIONS[1]],
            'counts' => ['sometimes', 'boolean'], 'expires_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before:+20 years'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'], 'client_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $ws = $this->current->get();
        $paidOn = self::day($data['paid_on'] ?? null);
        $manages = Gate::allows('ws.manageServices');
        $before = $paidOn !== null && $paidOn->format('Y-m-d') < CarbonImmutable::now($ws->timezone ?: 'America/Bogota')->format('Y-m-d');
        $counts = (bool) ($data['counts'] ?? (! $manages || ! $before));
        $amount = Decimal::of((string) $data['amount']);
        if (! $manages && (! $counts || (float) $amount <= 0)) {
            // Sin cobro son sesiones regaladas: lo decide quien administra los servicios, como ajustar sesiones.
            throw ValidationException::withMessages([! $counts ? 'counts' : 'amount' => __('Solo quien administra la agenda puede registrar un paquete que no cuenta como venta.')]);
        }
        $purchase = $this->guarded(fn (): PackagePurchase => $sell->register($ws, $model, $contact, new ManualSale(
            amount: $amount, method: (string) $data['method'], paidOn: $paidOn, alreadyUsed: (int) ($data['already_used'] ?? 0), counts: $counts,
            expiresOn: self::day($data['expires_on'] ?? null), note: isset($data['note']) ? (string) $data['note'] : null, clientId: isset($data['client_id']) ? (string) $data['client_id'] : null,
        ), self::userId($request)));

        return response()->json(['data' => $this->row($purchase->refresh(), $contact)], $purchase->wasRecentlyCreated ? 201 : 200);
    }

    /** GET bookings/package-purchases?state=&package=&q=&cursor= — los vendidos, con cuántos hay de cada estado */
    public function index(Request $request, PurchaseList $list): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate(['state' => ['sometimes', Rule::in(PurchaseList::STATES)], 'package' => ['sometimes', 'nullable', 'string', 'max:40'],
            'q' => ['sometimes', 'nullable', 'string', 'max:120'], 'cursor' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $ws = $this->current->get();
        $package = isset($data['package']) ? (BookingPackage::findByPublicId((string) $data['package']) ?? abort(404)) : null;
        $q = (string) ($data['q'] ?? '');
        $page = $list->query($ws, (string) ($data['state'] ?? 'all'), $package, $q)->cursorPaginate(PurchaseList::PER_PAGE);
        $rows = array_values($page->items());
        $people = Contact::query()->whereIn('id', array_map(fn (PackagePurchase $p) => $p->contact_id, $rows))->get()->keyBy('id');

        return response()->json([
            'data' => array_map(fn (array $row, PackagePurchase $p): array => $row + ['contact' => self::contact($people->get($p->contact_id))], $this->present->purchases($ws, $rows), $rows),
            'next_cursor' => $page->nextCursor()?->encode(), 'counts' => $list->counts($ws, $package, $q),
        ]);
    }

    /** GET bookings/package-purchases/{purchase} — con su libro, sus citas y lo que se propone devolver */
    public function show(string $purchase): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        [$model, $contact] = $this->find($purchase);

        return $this->detail($model, $contact);
    }

    /** POST bookings/package-purchases/{purchase}/adjust {amount, reason, expected?} — «Ajustar sesiones»; `expected`: las que veía */
    public function adjust(Request $request, string $purchase): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        [$model, $contact] = $this->find($purchase);
        $data = $request->validate(['amount' => ['required', 'integer', 'between:-'.PackageLedger::MAX.','.PackageLedger::MAX, 'not_in:0'], 'reason' => ['required', 'string', 'max:255'],
            'expected' => ['sometimes', 'nullable', 'integer', 'min:0']]);
        $this->guarded(function () use ($model, $data, $request): void {
            $this->ledger->adjust($model, (int) $data['amount'], (string) $data['reason'], self::userId($request), isset($data['expected']) ? (int) $data['expected'] : null);
        });
        $this->log('package.adjusted', $model, ['amount' => (int) $data['amount'], 'left' => $model->remaining, 'reason' => mb_substr((string) $data['reason'], 0, 200)], $request);

        return $this->detail($model, $contact);
    }

    /** POST bookings/package-purchases/{purchase}/expiry {until: AAAA-MM-DD|null, reason} — «Cambiar vencimiento»; null: no vence */
    public function expiry(Request $request, string $purchase): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        [$model, $contact] = $this->find($purchase);
        $data = $request->validate(['until' => ['present', 'nullable', 'date_format:Y-m-d', 'before:+20 years'], 'reason' => ['required', 'string', 'max:255']]);
        $ws = $this->current->get();
        $until = self::day($data['until'])?->shiftTimezone($ws->timezone ?: 'America/Bogota');
        $this->guarded(function () use ($model, $ws, $until, $data, $request): void {
            $this->ledger->moveExpiry($model, $until !== null ? PackageLedger::endOfDay($ws, $until) : null, (string) $data['reason'], self::userId($request));
        });
        $this->log('package.expiry', $model, ['until' => $data['until'], 'reason' => mb_substr((string) $data['reason'], 0, 200)], $request);

        return $this->detail($model, $contact);
    }

    /** POST bookings/package-purchases/{purchase}/refund {amount, reason?} — lo que ya se le devolvió; cierra el paquete */
    public function refund(Request $request, string $purchase, RefundPackage $refund): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        [$model, $contact] = $this->find($purchase);
        $data = $request->validate(['amount' => ['required', 'numeric', 'min:0', 'max:999999999'], 'reason' => ['sometimes', 'nullable', 'string', 'max:255']]);
        $this->guarded(function () use ($refund, $model, $data, $request): void {
            $refund->handle($this->current->get(), $model, (string) $data['amount'], isset($data['reason']) ? (string) $data['reason'] : null, self::userId($request));
        });

        return $this->detail($model, $contact);
    }

    /** POST bookings/appointments/{appointment}/package-return {reason} — la sesión de una cita que no asistió o canceló tarde vuelve */
    public function giveBack(Request $request, string $appointment): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = Appointment::findByPublicId($appointment) ?? abort(404);
        $contact = $this->person($model->contact_id);
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:255']])['reason'];
        $row = PackagePresenter::forAppointment($model) ?? abort(404);
        $done = $row['can_return'] === true && $this->guarded(fn (): bool => $this->ledger->giveBack($model, byBusiness: true, userId: self::userId($request), reason: $reason));
        if (! $done) {
            throw ValidationException::withMessages(['status' => $row['returned'] === true ? __('Esa sesión ya se devolvió.') : __('Solo se devuelve la sesión de una cita cancelada o a la que no asistió.')]);
        }
        $purchase = PackagePurchase::query()->findOrFail($model->package_purchase_id);
        $this->log('package.returned', $purchase, ['appointment' => $model->publicId(), 'left' => $purchase->remaining, 'reason' => mb_substr($reason, 0, 200)], $request);

        return $this->detail($purchase, $contact);
    }

    /** @param  array<string, mixed>  $data */
    private function log(string $action, PackagePurchase $purchase, array $data, Request $request): void
    {
        $this->audit->handle($action, $purchase, ['package' => $purchase->name] + $data, $this->current->id(), null, self::userId($request));
    }

    private function detail(PackagePurchase $purchase, Contact $contact): JsonResponse
    {
        return response()->json(['data' => $this->present->detail($this->current->get(), $purchase->refresh()) + ['contact' => self::contact($contact), 'can_manage' => Gate::allows('ws.manageServices')]]);
    }

    /** @return array<string, mixed> */
    private function row(PackagePurchase $purchase, Contact $contact): array
    {
        return $this->present->purchase($this->current->get(), $purchase) + ['contact' => self::contact($contact)];
    }

    /** @return array{id: string, name: string|null, email: string|null, phone: string|null}|null */
    private static function contact(?Contact $c): ?array
    {
        return $c === null ? null : ['id' => $c->publicId(), 'name' => $c->displayName() !== '' ? $c->displayName() : null, 'email' => ContactAccess::email($c->email), 'phone' => ContactAccess::phone($c->phone)];
    }

    /**
     * El paquete y la persona a quien se le vende.
     *
     * @return array{0: BookingPackage, 1: Contact}
     */
    private function target(Request $request, string $package): array
    {
        Gate::authorize('ws.useLeads');
        Gate::authorize('ws.useInbox');
        $model = BookingPackage::findByPublicId($package) ?? abort(404);

        return [$model, ContactAccess::find((string) $request->validate(['contact' => ['required', 'string', 'max:40']])['contact'])];
    }

    /** @return array{0: PackagePurchase, 1: Contact} */
    private function find(string $purchase): array
    {
        $model = PackagePurchase::findByPublicId($purchase) ?? abort(404);

        return [$model, $this->person($model->contact_id)];
    }

    /** Quien no ve todos los contactos solo abre lo de las personas que ve, igual que en la agenda. */
    private function person(string $contactId): Contact
    {
        $visible = Contact::query()->whereKey($contactId);
        ContactAccess::scope($visible);

        return $visible->first() ?? abort(404);
    }

    /**
     * Lo que no se puede ahora, como un error que la pantalla muestra.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function guarded(Closure $work): mixed
    {
        try {
            return $work();
        } catch (BookingBusy|InvalidArgumentException|PaymentLinkFailed|PackageNotSellable $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }
    }

    private static function day(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && $value !== '' ? CarbonImmutable::createFromFormat('!Y-m-d', $value) ?: null : null;
    }

    private static function userId(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
