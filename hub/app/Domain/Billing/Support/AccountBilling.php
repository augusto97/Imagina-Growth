<?php

declare(strict_types=1);

namespace App\Domain\Billing\Support;

use App\Domain\Agency\Support\AgencyAccess;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use Illuminate\Support\Facades\Gate;

/** Quién maneja la facturación de una cuenta y qué cobro automático se le muestra. */
final class AccountBilling
{
    /**
     * ¿Maneja la facturación de la cuenta? (0.67.0, auditoría D3). El dueño del negocio en una cuenta directa; en una
     * cuenta de agencia, la cuenta, el plan y las facturas son de la agencia: solo su dueña (`agency_owner`). El dueño
     * de un cliente de la agencia ve su plan y su uso, no las facturas de la agencia ni pide planes por ella.
     */
    public static function managedByCurrentUser(Account $account): bool
    {
        if (! Gate::allows('ws.manageBilling')) {
            return false;
        }
        if ($account->type !== AccountType::Agency) {
            return true;
        }
        $user = request()->user();

        return $user instanceof User && AgencyAccess::isOwner($user, (string) $account->id);
    }

    /** La que cobra; si no hay, la que está por autorizar; si no, la última que terminó hace poco. */
    public static function subscription(Account $account): ?BillingSubscription
    {
        return BillingSubscription::liveFor($account->id)
            ?? BillingSubscription::query()->where('account_id', $account->id)->where('status', BillingSubscription::PENDING)->latest('id')->first()
            ?? BillingSubscription::query()->where('account_id', $account->id)->where('status', BillingSubscription::CANCELLED)
                ->where(fn ($q) => $q->where('ends_at', '>', now())->orWhere('cancelled_at', '>', now()->subDays(30)))->latest('cancelled_at')->first();
    }
}
