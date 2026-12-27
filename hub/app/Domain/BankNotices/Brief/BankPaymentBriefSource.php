<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Brief;

use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefSource;
use App\Domain\Home\Brief\Sources\OwnPoint;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Los pagos que avisó el banco, en «Para hoy» (0.96.0): los que falta confirmar y, para quien administra, el aviso que no se sabe leer. Uno por
 * confirmar es un cliente que ya pagó y sigue esperando.
 */
final class BankPaymentBriefSource implements BriefSource
{
    /** Días hacia atrás: uno más viejo sigue en Cobros, pero ya no es de hoy. */
    private const DAYS = 14;

    public function group(): string
    {
        return 'money';
    }

    public function points(Workspace $workspace, BriefContext $context): array
    {
        if (! $context->role->can('useInbox') || ! $context->role->can('viewAllContacts')) {
            return [];
        }
        $open = fn () => BankPayment::query()->where('workspace_id', $workspace->id)->where('state', BankPayment::OPEN)->where('sent_at', '>=', now()->subDays(self::DAYS));
        $count = $open()->count();
        $first = $count === 1 ? $open()->first() : null;
        $points = [];
        if ($count > 0) {
            $points[] = OwnPoint::make('bank_payments', $this->group(), BriefPoint::LOSING, ['kind' => 'link', 'to' => 'cobros/banco'.($first !== null ? '?pago='.$first->publicId() : '')], $count,
                why: trans_choice('brief.points.bank_payments.why', $count, ['amount' => $first !== null ? OrderActions::money((string) $first->amount, (string) $first->currency) : '']));
        }
        if ($context->role->can('manageWorkspace') && BankPayment::query()->where('workspace_id', $workspace->id)->where('state', BankPayment::UNREAD)->exists()) {
            $points[] = OwnPoint::make('bank_teach', $this->group(), BriefPoint::GAIN, ['kind' => 'link', 'to' => 'cobros/banco'], ability: 'manageWorkspace');
        }

        return $points;
    }
}
