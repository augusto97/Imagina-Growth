<?php

declare(strict_types=1);

namespace App\Domain\Billing\Support;

use App\Domain\Agency\Support\AgencyAccess;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Support\WorkspaceOwners;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Quién maneja la facturación de una cuenta y qué cobro automático se le muestra. */
final class AccountBilling
{
    /**
     * ¿Maneja la facturación de la cuenta? (0.67.0, auditoría D3). El dueño del negocio en una cuenta directa; en una
     * cuenta de agencia, la cuenta, el plan y las facturas son de la agencia: solo su dueña (`agency_owner`). El dueño
     * de un cliente de la agencia ve su plan y su uso, no las facturas de la agencia ni pide planes por ella.
     * Si no hay quien la maneje, `standsIn`.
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

        return $user instanceof User && (AgencyAccess::isOwner($user, (string) $account->id) || self::standsIn($user, $account));
    }

    /** El permiso `ws.manageBilling`: el dueño o quien hace sus veces. */
    public static function allowed(User $user): bool
    {
        $current = app(CurrentWorkspace::class);
        if ($current->role() !== WorkspaceRole::Admin) {
            return $current->role()?->can('manageBilling') ?? false;
        }
        $account = Account::query()->find($current->get()->account_id);

        return $account !== null && self::standsIn($user, $account);
    }

    /**
     * Hace las veces del dueño para ver el plan y pagar cuando la cuenta no tiene ninguno (0.81.0): un administrador de sus
     * negocios o, en una agencia, alguien de su equipo. Quien entra como soporte de la plataforma, no.
     */
    public static function standsIn(User $user, Account $account): bool
    {
        return self::standInFor($user, [(string) $account->id]) !== [];
    }

    /**
     * Lo mismo para varias cuentas a la vez (`/api/me`).
     *
     * @param  list<string>  $accountIds
     * @return list<string>
     */
    public static function standInFor(User $user, array $accountIds): array
    {
        $without = WorkspaceOwners::accountsWithout($accountIds);

        return $without === [] ? [] : array_values(DB::table('accounts')->whereIn('accounts.id', $without)
            ->where(fn ($q) => $q->where(fn ($a) => $a->where('accounts.type', AccountType::Agency->value)
                ->whereExists(fn ($w) => $w->selectRaw('1')->from('account_user')->whereColumn('account_user.account_id', 'accounts.id')->where('account_user.user_id', $user->id)))
                ->orWhere(fn ($d) => $d->where('accounts.type', '!=', AccountType::Agency->value)
                    ->whereExists(fn ($w) => $w->selectRaw('1')->from('workspaces')->join('workspace_user', 'workspace_user.workspace_id', '=', 'workspaces.id')
                        ->whereColumn('workspaces.account_id', 'accounts.id')->where('workspace_user.user_id', $user->id)->where('workspace_user.role', WorkspaceRole::Admin->value))))
            ->pluck('accounts.id')->map(fn ($id) => (string) $id)->all());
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
