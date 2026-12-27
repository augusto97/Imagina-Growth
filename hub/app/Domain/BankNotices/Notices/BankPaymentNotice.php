<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Notices;

use App\Domain\BankNotices\Actions\ConfirmBankPayment;
use App\Domain\BankNotices\Matching\PaymentMatch;
use App\Domain\BankNotices\Matching\PaymentMatcher;
use App\Domain\BankNotices\Models\BankNoticeSender;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\BankNotices\Support\AutoConfirm;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Lo que se le avisa al equipo de los pagos que avisa el banco (0.96.0).
 */
final class BankPaymentNotice
{
    /** Hay uno que no se sabe leer: se dice una vez por banco, y otra si después de enseñarlo vuelve a pasar. */
    public static function toTeach(Workspace $workspace, BankPayment $payment): void
    {
        $sender = BankNoticeSender::query()->where('workspace_id', $workspace->id)->where('domain', $payment->domain)->first();
        if ($payment->reason === BankPayment::NEW) {
            $first = BankPayment::query()->where('workspace_id', $workspace->id)->where('domain', $payment->domain)->where('state', BankPayment::UNREAD)->min('id');
            if ($first !== $payment->id) {
                return;
            }
        } elseif ($sender === null || BankNoticeSender::query()->whereKey($sender->id)->whereNull('asked_at')->update(['asked_at' => now()]) === 0) {
            return;
        }
        $name = $sender !== null ? $sender->name : $payment->domain;
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'payment.bank_teach', group: 'connections',
            title: match ($payment->reason) {
                BankPayment::CHANGED => __('Llegó un aviso de :bank que no sabemos leer', ['bank' => $name]),
                BankPayment::RECIPIENT => __('Llegó un aviso de :bank para otro correo', ['bank' => $name]),
                default => __('Llegó un aviso de pago de tu banco'),
            },
            body: match ($payment->reason) {
                BankPayment::CHANGED => __('Quizá el banco cambió su correo. Enséñanos otra vez cuál es el valor y los siguientes se leen solos.'),
                BankPayment::RECIPIENT => __('No es para el correo de siempre, así que no lo contamos. Míralo y dinos si es tuyo.'),
                default => __('Toca el valor y quién pagó, y desde ahí reconocemos los siguientes.'),
            },
            path: 'cobros/banco', dedupe: 'bank:teach:'.$payment->id,
        ));
    }

    /**
     * Llegó un pago: a quien administra el negocio siempre, y a quien atiende a esa persona si se sabe quién es. El nombre de quien pagó solo le llega
     * a quien ve a todos los clientes.
     *
     * @param  BankPayment|null  $done  ya se confirmó solo
     */
    public static function arrived(Workspace $workspace, BankPayment $payment, PaymentMatch $match, PaymentMatcher $matcher, ?BankPayment $done = null): void
    {
        $one = $match->proposed();
        $who = $one !== null ? $matcher->name($one->of) : null;
        $target = $one !== null ? ($who !== null ? (string) __(':what de :name', ['what' => $one->of->label, 'name' => $who]) : $one->of->label) : null;
        $body = match (true) {
            $done !== null => __('Se confirmó solo: :target.', ['target' => $target]),
            $target !== null => __('Parece ser: :target. Confírmalo con un toque.', ['target' => $target]),
            $match->state === PaymentMatch::SEVERAL => __('Hay más de uno que espera ese valor. Escoge de quién es.'),
            default => __('No sabemos de quién es. Búscalo y queda anotado.'),
        };
        $amount = OrderActions::money((string) $payment->amount, (string) $payment->currency);
        $chat = $one !== null ? ConfirmBankPayment::chatOf($workspace, $one->of) : null;
        $watch = $chat !== null ? InboxAlerts::targets($workspace, $chat->assignee_id, $chat->team_id) : ($one?->of->ownerId !== null ? [$one->of->ownerId] : []);
        $managers = array_values(array_intersect(AssignConversation::managers($workspace->id), AssignConversation::agents($workspace->id)));
        $sees = array_values(array_filter($watch, fn (string $id): bool => InboxAlerts::role($workspace, $id)?->can('viewAllContacts') === true));
        $only = array_values(array_diff(array_filter($watch, fn (string $id): bool => InboxAlerts::role($workspace, $id)?->can('useInbox') === true), $sees, $managers));
        $path = 'cobros/banco?pago='.$payment->publicId();
        $title = $payment->payer !== null ? __('Llegaron :amount de :payer', ['amount' => $amount, 'payer' => $payment->payer]) : __('Llegaron :amount', ['amount' => $amount]);
        foreach ([[array_values(array_unique([...$managers, ...$sees])), $title, $path], [$only, __('Llegaron :amount', ['amount' => $amount]), $chat !== null ? 'bandeja/'.$chat->publicId() : $path]] as [$users, $says, $to]) {
            if ($users !== []) {
                DeliverTeamNotice::for($workspace, new TeamNotice(kind: 'payment.bank', group: 'conversations', title: $says, body: $body, path: $to, dedupe: 'bank:paid:'.$payment->id,
                    subjectType: 'bank_payment', subjectId: $payment->id, userIds: $users, privateBody: true));
            }
        }
    }

    /** Alguien soltó uno que se había confirmado solo. */
    public static function autoOff(Workspace $workspace, BankNoticeSender $sender, BankPayment $payment): void
    {
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'payment.bank_auto_off', group: 'connections',
            title: __('Los pagos de :bank ya no se confirman solos', ['bank' => $sender->name]),
            body: __('Alguien soltó uno porque no era de ahí. Desde ahora los confirma una persona. Lo puedes volver a encender después de confirmar :count seguidos bien.', ['count' => AutoConfirm::NEEDED]),
            path: 'cobros/banco', dedupe: 'bank:auto-off:'.$payment->id.':'.now()->getTimestamp(),
        ));
    }
}
