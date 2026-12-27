<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Http;

use App\Domain\BankNotices\Actions\ConfirmBankPayment;
use App\Domain\BankNotices\Actions\DismissBankPayment;
use App\Domain\BankNotices\Actions\UndoBankPayment;
use App\Domain\BankNotices\Matching\ExpectedPayment;
use App\Domain\BankNotices\Matching\PaymentTargets;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\BankNotices\Support\BankPaymentRefused;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Support\NotYet;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Los pagos que avisó el banco (0.96.0, docs/diseno/correo-que-entra.md §5): Cobros → «Avisos del banco» y la tarjeta del chat. Quien usa la bandeja
 * confirma los de sus clientes; quien ve a todos los clientes, todos.
 */
final class BankPaymentsController
{
    private const PAGE = 30;

    public function __construct(private readonly CurrentWorkspace $current, private readonly BankPaymentPresenter $present, private readonly InboxAccess $access) {}

    /** GET bank-payments?state=open|confirmed|dismissed&before=bpa_… */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate(['state' => ['sometimes', Rule::in([BankPayment::OPEN, BankPayment::CONFIRMED, BankPayment::DISMISSED])], 'before' => ['sometimes', 'string', 'max:40']]);
        [$ws, $userId, $seesAll, $state] = [$this->current->get(), InboxAccess::userId($request), InboxAccess::seesAll(), (string) ($data['state'] ?? BankPayment::OPEN)];
        if ($state === BankPayment::OPEN) {
            return response()->json(['data' => $this->present->open($ws, $userId, $seesAll), 'next' => null]);
        }
        if ($state === BankPayment::DISMISSED && ! $seesAll) {
            return response()->json(['data' => [], 'next' => null]);
        }
        $last = isset($data['before']) ? BankPayment::findByPublicId((string) $data['before']) : null;
        $query = BankPayment::query()->where('workspace_id', $ws->id)->where('state', $state)
            ->when($last !== null, fn ($q) => $q->where(fn ($w) => $w->where('resolved_at', '<', $last?->resolved_at)->orWhere(fn ($x) => $x->where('resolved_at', $last?->resolved_at)->where('id', '<', $last?->id))));
        if (! $seesAll) {
            $query->whereHas('contact', fn ($q) => ContactAccess::scopeFor($q, false, $userId));
        }
        $rows = $query->orderByDesc('resolved_at')->orderByDesc('id')->limit(self::PAGE + 1)->get();
        $more = $rows->count() > self::PAGE;
        $rows = $rows->take(self::PAGE);

        return response()->json(['data' => $this->present->rows($ws, $rows, $userId, $seesAll), 'next' => $more ? $rows->last()?->publicId() : null]);
    }

    /** GET bank-payments/{payment} */
    public function show(Request $request, string $payment): JsonResponse
    {
        return response()->json(['data' => $this->row($request, $this->find($request, $payment))]);
    }

    /** GET inbox/conversations/{conversation}/bank-payments: los que parecen ser de quien escribe en este chat. */
    public function ofChat(Request $request, string $conversation): JsonResponse
    {
        $chat = $this->access->find($request, $conversation);

        return response()->json(['data' => $chat->contact_id === null ? [] : $this->present->open($this->current->get(), InboxAccess::userId($request), InboxAccess::seesAll(), $chat->contact_id)]);
    }

    /** GET bank-payments/{payment}/search?q= : de quién puede ser, si la app no lo encontró. */
    public function search(Request $request, string $payment): JsonResponse
    {
        $model = $this->find($request, $payment);
        $q = (string) $request->validate(['q' => ['required', 'string', 'max:80']])['q'];
        [$ws, $userId, $seesAll] = [$this->current->get(), InboxAccess::userId($request), InboxAccess::seesAll()];
        $found = PaymentTargets::search($ws, $q, (string) $model->amount, (string) $model->currency, fn ($people) => ContactAccess::scopeFor($people, $seesAll, $userId), $seesAll);

        return response()->json(['data' => $this->present->targets($ws, $model, $found, $userId, $seesAll)]);
    }

    /** POST bank-payments/{payment}/confirm {kind, id, as?, notify?, message?} */
    public function confirm(Request $request, string $payment, ConfirmBankPayment $confirm, SendInboxMessage $send): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(ExpectedPayment::KINDS)], 'id' => ['required', 'string', 'max:40'], 'as' => ['nullable', Rule::in(ConfirmBankPayment::WAYS)],
            'notify' => ['sometimes', 'boolean'], 'message' => ['nullable', 'string', 'max:1000'],
        ]);
        [$ws, $userId] = [$this->current->get(), InboxAccess::userId($request)];
        $model = $this->find($request, $payment);
        $id = PaymentTargets::decode((string) $data['kind'], (string) $data['id']);
        $target = $id !== null && $model->currency !== null ? PaymentTargets::find($ws->id, (string) $data['kind'], $id, $model->currency) : null;
        abort_if($target === null, 404, __('Eso ya no espera un pago. Búscalo otra vez.'));
        abort_unless(InboxAccess::seesAll() || $target->ownerId === $userId || $this->seesPerson($target->contactId, $userId), 404);
        $was = $model->state;
        try {
            $done = $confirm->handle($ws, $model, $target->kind, $target->id, $userId, isset($data['as']) ? (string) $data['as'] : null);
        } catch (BankPaymentRefused $e) {
            return self::refused($e);
        }
        $notice = $was === BankPayment::OPEN && ($data['notify'] ?? false) === true && $done->outcome !== BankPayment::ALREADY && ! $target->agenda
            ? $this->tellClient($request, $done, $target, $data['message'] ?? null, $send) : null;

        return response()->json(['data' => $this->row($request, $done), 'notice' => $notice]);
    }

    /** POST bank-payments/{payment}/undo */
    public function undo(Request $request, string $payment, UndoBankPayment $undo): JsonResponse
    {
        $model = $this->find($request, $payment);
        abort_unless(BankPaymentPresenter::canUndo($model), 403, __('Pasó más de un día: pídeselo a quien administra los cobros.'));
        try {
            $done = $undo->handle($this->current->get(), $model, InboxAccess::userId($request));
        } catch (BankPaymentRefused $e) {
            return self::refused($e);
        }

        return response()->json(['data' => $this->row($request, $model->refresh())] + $done);
    }

    /** POST bank-payments/{payment}/dismiss {reason: not_sale|repeated} */
    public function dismiss(Request $request, string $payment, DismissBankPayment $dismiss): JsonResponse
    {
        Gate::authorize('ws.viewAllContacts');
        $reason = (string) $request->validate(['reason' => ['required', Rule::in([BankPayment::NOT_SALE, BankPayment::REPEATED])]])['reason'];

        return $this->change($request, $payment, fn (BankPayment $p) => $dismiss->handle($this->current->get(), $p, $reason, InboxAccess::userId($request)));
    }

    /** POST bank-payments/{payment}/reopen */
    public function reopen(Request $request, string $payment, DismissBankPayment $dismiss): JsonResponse
    {
        Gate::authorize('ws.viewAllContacts');

        return $this->change($request, $payment, fn (BankPayment $p) => $dismiss->back($p, InboxAccess::userId($request)));
    }

    /** @param callable(BankPayment): void $do */
    private function change(Request $request, string $payment, callable $do): JsonResponse
    {
        $model = $this->find($request, $payment);
        try {
            $do($model);
        } catch (BankPaymentRefused $e) {
            return self::refused($e);
        }

        return response()->json(['data' => $this->row($request, $model->refresh())]);
    }

    /** El pago, si quien pregunta lo puede ver. */
    private function find(Request $request, string $id): BankPayment
    {
        Gate::authorize('ws.useInbox');
        $model = BankPayment::findByPublicId($id) ?? abort(404);
        abort_if(in_array($model->state, [BankPayment::UNREAD, BankPayment::UNPROVEN], true) || $this->row($request, $model) === null, 404);

        return $model;
    }

    /** @return array<string, mixed>|null */
    private function row(Request $request, BankPayment $payment): ?array
    {
        return $this->present->rows($this->current->get(), new Collection([$payment]), InboxAccess::userId($request), InboxAccess::seesAll())[0] ?? null;
    }

    private function seesPerson(?string $contactId, string $userId): bool
    {
        $query = Contact::query()->whereKey($contactId ?? '-');
        ContactAccess::scopeFor($query, false, $userId);

        return $query->exists();
    }

    /** @return array{status: string, message: string|null} */
    private function tellClient(Request $request, BankPayment $payment, ExpectedPayment $target, mixed $message, SendInboxMessage $send): array
    {
        $chat = $payment->conversation_id !== null ? Conversation::query()->find($payment->conversation_id) : null;
        if ($chat === null || ! $this->access->sees($request, $chat)) {
            return ['status' => 'denied', 'message' => __('No tiene un chat que puedas abrir: avísale por otro medio.')];
        }
        $text = is_string($message) && trim($message) !== '' ? trim($message) : ConfirmBankPayment::message($payment, $target);
        // La misma clave que «Confirmar pago» en el chat: el mismo pedido no se agradece dos veces.
        $key = $target->kind === ExpectedPayment::ORDER && $payment->outcome === BankPayment::PAID ? 'paid-'.$target->id : 'bank-'.$payment->id;
        try {
            $sent = $send->handle($chat, ['type' => 'text', 'text' => $text, 'client_id' => $key, 'keep_ai' => true], InboxAccess::userId($request));
        } catch (InvalidArgumentException) {
            return ['status' => 'denied', 'message' => __('El pago quedó confirmado, pero el aviso al cliente no salió: escríbele desde el chat.')];
        }

        return ['status' => $sent['status'], 'message' => match ($sent['status']) {
            DispatchResult::QUEUED, DispatchResult::DUPLICATE => null,
            DispatchResult::DEFERRED => (string) __('El aviso al cliente todavía no sale.').' '.NotYet::message($this->current->get(), $sent['reason'], $sent['until']),
            default => (string) __('El pago quedó confirmado, pero el aviso al cliente no salió: escríbele desde el chat.'),
        }];
    }

    private static function refused(BankPaymentRefused $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], $e->status);
    }
}
