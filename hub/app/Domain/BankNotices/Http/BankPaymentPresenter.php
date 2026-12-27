<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Http;

use App\Domain\BankNotices\Actions\ConfirmBankPayment;
use App\Domain\BankNotices\Actions\UndoBankPayment;
use App\Domain\BankNotices\Matching\Candidate;
use App\Domain\BankNotices\Matching\ExpectedPayment;
use App\Domain\BankNotices\Matching\PayerName;
use App\Domain\BankNotices\Matching\PaymentMatch;
use App\Domain\BankNotices\Matching\PaymentMatcher;
use App\Domain\BankNotices\Models\BankNoticeSender;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Queries\ContactChats;
use App\Domain\Inbox\Support\ChatPayments;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Money\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Los pagos que avisó el banco, como los ve cada quien (0.96.0). Quien ve a todos los clientes los ve completos; quien solo ve los suyos, solo lo que
 * parece ser de ellos y sin el nombre de quien pagó.
 */
final class BankPaymentPresenter
{
    private const MATCHED = 60;

    public function __construct(private readonly ContactChats $chats) {}

    /**
     * Los que faltan por confirmar, del más nuevo al más viejo.
     *
     * @param  string|null  $contactId  solo lo que parece ser de esa persona (la tarjeta del chat)
     * @return list<array<string, mixed>>
     */
    public function open(Workspace $workspace, string $userId, bool $seesAll, ?string $contactId = null): array
    {
        $payments = BankPayment::query()->where('workspace_id', $workspace->id)->where('state', BankPayment::OPEN)->orderByDesc('sent_at')->orderByDesc('id')->limit($contactId === null && $seesAll ? 200 : self::MATCHED)->get();

        return $this->rows($workspace, $payments, $userId, $seesAll, $contactId);
    }

    /**
     * @param  Collection<int, BankPayment>  $payments
     * @return list<array<string, mixed>>
     */
    public function rows(Workspace $workspace, Collection $payments, string $userId, bool $seesAll, ?string $contactId = null): array
    {
        if ($payments->isEmpty()) {
            return [];
        }
        $open = $payments->filter(fn (BankPayment $p): bool => $p->isOpen());
        $matcher = PaymentMatcher::for($workspace->id, ...$open->all());
        $matches = $open->mapWithKeys(fn (BankPayment $p): array => [$p->id => $matcher->match($p)])->all();
        $candidates = array_merge([], ...array_map(fn (PaymentMatch $m): array => $m->candidates, array_values($matches)));
        $detail = $this->detail($workspace, [...array_map(fn (Candidate $c): ?string => $c->of->contactId, $candidates), ...$payments->pluck('contact_id')->all()],
            array_map(fn (Candidate $c): ExpectedPayment => $c->of, $candidates), $userId, $seesAll);
        $banks = BankNoticeSender::query()->where('workspace_id', $workspace->id)->pluck('name', 'id')->all();
        $twins = BankPayment::query()->where('workspace_id', $workspace->id)->whereIn('id', $payments->pluck('maybe_same_as')->filter()->all())->get()->keyBy('id');
        $users = User::query()->whereIn('id', $payments->pluck('resolved_by')->filter()->unique()->all())->pluck('name', 'id')->all();
        $records = PaymentLink::query()->where('workspace_id', $workspace->id)->whereIn('id', $payments->pluck('record_id')->filter()->all())->get()->keyBy('id');

        $out = [];
        foreach ($payments as $payment) {
            $match = $matches[$payment->id] ?? null;
            $shown = $match !== null ? array_values(array_filter($match->candidates, fn (Candidate $c): bool => $contactId !== null ? $c->of->contactId === $contactId : $this->sees($c->of, $detail, $userId, $seesAll))) : [];
            $mine = $payment->contact_id !== null && isset($detail['people'][$payment->contact_id]) && $detail['people'][$payment->contact_id]['can_open'];
            if (($contactId !== null || ! $seesAll) && ($match !== null ? $shown === [] : ! $mine)) {
                continue;
            }
            $twin = $payment->maybe_same_as !== null ? $twins->get($payment->maybe_same_as) : null;
            $record = $payment->record_id !== null ? $records->get($payment->record_id) : null;
            $out[] = [
                'id' => $payment->publicId(), 'state' => $payment->state, 'reason' => $payment->reason, 'amount' => $payment->amount, 'currency' => $payment->currency,
                'paid_at' => ($payment->paid_at ?? $payment->sent_at)->toIso8601String(), 'bank' => $banks[$payment->sender_id] ?? $payment->domain,
                'payer' => $seesAll ? $payment->payer : null, 'reference' => $seesAll ? $payment->reference : null,
                'maybe_same' => $twin instanceof BankPayment ? ['id' => $twin->publicId(), 'state' => $twin->state, 'paid_at' => ($twin->paid_at ?? $twin->sent_at)->toIso8601String()] : null,
                // Si el que se propone no lo puede ver, para esta persona no hay uno claro.
                'match' => $match === null ? null : ($match->proposed() !== null && ! in_array($match->proposed(), $shown, true) ? PaymentMatch::SEVERAL : $match->state),
                'candidates' => array_map(fn (Candidate $c): array => $this->candidate($payment, $c, $detail, $seesAll), $shown),
                'target' => $payment->target_kind !== null && $payment->target_id !== null && ! $payment->isOpen() ? [
                    'kind' => $payment->target_kind, 'id' => PrefixedId::encode(ExpectedPayment::prefix($payment->target_kind), $payment->target_id), 'label' => $payment->target_label,
                    'contact' => $payment->contact_id !== null ? ($detail['people'][$payment->contact_id] ?? null) : null,
                ] : null,
                'outcome' => $payment->outcome, 'auto' => $payment->auto, 'by' => $payment->resolved_by !== null ? ($users[$payment->resolved_by] ?? null) : null, 'resolved_at' => $payment->resolved_at?->toIso8601String(),
                'can_undo' => $payment->state === BankPayment::CONFIRMED && self::canUndo($payment), 'stays' => $payment->state === BankPayment::CONFIRMED ? UndoBankPayment::stays($payment, $record) : null,
            ];
        }

        return $out;
    }

    /**
     * Lo que se encontró al buscar de quién es.
     *
     * @param  list<ExpectedPayment>  $found
     * @return list<array<string, mixed>>
     */
    public function targets(Workspace $workspace, BankPayment $payment, array $found, string $userId, bool $seesAll): array
    {
        $detail = $this->detail($workspace, array_map(fn (ExpectedPayment $e): ?string => $e->contactId, $found), $found, $userId, $seesAll);

        return array_map(function (ExpectedPayment $e) use ($payment, $detail, $seesAll): array {
            $diff = $e->amount !== null && ! $e->asks((string) $payment->amount) ? Decimal::sub((string) $payment->amount, $e->amount) : null;

            return $this->candidate($payment, new Candidate($e, $diff, PayerName::compare($payment->payer, $detail['people'][(string) $e->contactId]['name'] ?? null), null), $detail, $seesAll);
        }, $found);
    }

    public static function canUndo(BankPayment $payment): bool
    {
        return $payment->resolved_at?->gt(now()->subHours(UndoBankPayment::HOURS)) === true || Gate::allows('ws.manageServices');
    }

    /**
     * @param  array<int, string|null>  $contactIds
     * @param  array<int, ExpectedPayment>  $items
     * @return array{people: array<string, array{id: string, name: string|null, can_open: bool, phone_end: string|null, conversation_id: string|null}>, blocked: array<string, string>}
     */
    private function detail(Workspace $workspace, array $contactIds, array $items, string $userId, bool $seesAll): array
    {
        $ids = array_values(array_unique(array_filter($contactIds)));
        $contacts = Contact::query()->where('workspace_id', $workspace->id)->whereIn('id', $ids)->get();
        $visible = Contact::query()->where('workspace_id', $workspace->id)->whereIn('id', $ids);
        ContactAccess::scopeFor($visible, $seesAll, $userId);
        $seen = array_flip($visible->pluck('id')->all());
        $chats = $this->chats->peek(array_map(strval(...), $ids), $userId, $seesAll, 1);
        $people = $contacts->mapWithKeys(fn (Contact $c): array => [$c->id => ['id' => $c->publicId(), 'name' => $c->displayName() !== '' ? $c->displayName() : null, 'can_open' => isset($seen[$c->id]),
            // Dos personas con el mismo nombre se distinguen por cómo termina su teléfono.
            'phone_end' => isset($seen[$c->id]) && $c->phone !== null ? mb_substr($c->phone, -4) : null, 'conversation_id' => $chats[$c->id]['conversation_id'] ?? null]])->all();

        // Un pedido se da por pagado en su tienda: si no está conectada o su plugin es viejo, no se puede desde aquí.
        $blocked = [];
        $orders = Order::query()->where('workspace_id', $workspace->id)->whereIn('id', array_map(fn (ExpectedPayment $e): string => $e->id, array_filter($items, fn (ExpectedPayment $e): bool => $e->kind === ExpectedPayment::ORDER && ! $e->paid)))->get(['id', 'site_id']);
        $sites = Site::query()->where('workspace_id', $workspace->id)->whereIn('id', $orders->pluck('site_id')->unique()->all())->get()->keyBy('id');
        foreach ($orders as $order) {
            $site = $sites->get($order->site_id);
            $why = ChatPayments::blocked($site);
            if ($why !== null) {
                $blocked[$order->id] = ChatPayments::blockedMessage($why, $site);
            }
        }

        return ['people' => $people, 'blocked' => $blocked];
    }

    /** @param array{people: array<string, array{id: string, name: string|null, can_open: bool, phone_end: string|null, conversation_id: string|null}>, blocked: array<string, string>} $detail */
    private function sees(ExpectedPayment $of, array $detail, string $userId, bool $seesAll): bool
    {
        return $seesAll || $of->ownerId === $userId || ($of->contactId !== null && ($detail['people'][$of->contactId]['can_open'] ?? false));
    }

    /**
     * @param  array{people: array<string, array{id: string, name: string|null, can_open: bool, phone_end: string|null, conversation_id: string|null}>, blocked: array<string, string>}  $detail
     * @return array<string, mixed>
     */
    private function candidate(BankPayment $payment, Candidate $c, array $detail, bool $seesAll): array
    {
        $of = $c->of;
        $person = $of->contactId !== null ? ($detail['people'][$of->contactId] ?? null) : null;

        return ['kind' => $of->kind, 'id' => $of->publicId(), 'label' => $of->label, 'contact' => $person, 'expects' => $of->amount, 'since' => $of->since?->toIso8601String(),
            'difference' => $c->diff, 'name' => $seesAll ? $c->name : ($c->backed() ? $c->name : null), 'receipt' => $c->receipt, 'paid' => $of->paid, 'agreed' => $of->agreed,
            'blocked' => $detail['blocked'][$of->id] ?? null,
            'message' => ! $of->paid && ! $of->agenda && ($person['conversation_id'] ?? null) !== null ? ConfirmBankPayment::message($payment, $of) : null];
    }
}
