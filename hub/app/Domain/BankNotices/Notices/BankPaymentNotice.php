<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Notices;

use App\Domain\BankNotices\Models\BankNoticeSender;
use App\Domain\BankNotices\Models\BankPayment;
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
}
