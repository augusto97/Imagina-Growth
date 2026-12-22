<?php

declare(strict_types=1);

namespace App\Domain\Billing\Usage;

use App\Domain\Workspaces\Enums\AccountRole;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceOwners;

/** A quién le escribe la facturación: el correo de cobro de la cuenta y quien la maneja. */
final class BillingRecipients
{
    /** @return list<string> quienes administran la plataforma: pedidos de cambio de plan y pagos por revisar */
    public static function platform(): array
    {
        $emails = User::query()->where('is_platform_admin', true)->limit(20)->pluck('email')->map(fn ($e) => (string) $e)->all();
        $extra = config('igr-plans.invoices.platform_email');
        if (is_string($extra) && $extra !== '') {
            $emails[] = $extra;
        }

        return array_values(array_unique($emails));
    }

    /**
     * El correo de cobro de la cuenta y quien la maneja:
     * - cuenta directa: los dueños de sus negocios o, si no hay ninguno, sus administradores (`WorkspaceOwners`);
     * - cuenta de una agencia: la agencia. Sus clientes no reciben las facturas de la agencia (0.81.0).
     *
     * Con `$workspace`, lo que solo le pasa a ese negocio: su gente y quien paga.
     *
     * @return list<string>
     */
    public static function for(Account $account, ?Workspace $workspace = null): array
    {
        $emails = [(string) $account->billing_email, ...($workspace !== null ? WorkspaceOwners::emails($workspace) : [])];
        if ($account->type === AccountType::Agency) {
            if ($workspace === null || $emails[0] === '') {
                $emails = [...$emails, ...self::agency($account)];
            }
        } elseif ($workspace === null) {
            // Con un dueño en cualquiera de sus negocios basta: los administradores de los demás no ven las facturas.
            $role = WorkspaceOwners::missing($account) ? WorkspaceRole::Admin : WorkspaceRole::Owner;
            foreach (Workspace::query()->where('account_id', $account->id)->orderBy('created_at')->get() as $ws) {
                $emails = [...$emails, ...$ws->users()->wherePivot('role', $role->value)->pluck('email')->map(fn ($e) => (string) $e)->all()];
            }
        }

        return array_slice(array_values(array_unique(array_filter($emails, fn (string $e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false))), 0, 10);
    }

    /** @return list<string> la dueña de la agencia o, si no tiene, su equipo */
    private static function agency(Account $account): array
    {
        $people = $account->users()->orderBy('account_user.created_at')->get();
        $owners = $people->filter(fn (User $u) => $u->getRelationValue('pivot')?->getAttribute('role') === AccountRole::AgencyOwner->value);

        return array_values(($owners->isNotEmpty() ? $owners : $people)->map(fn (User $u) => (string) $u->email)->all());
    }
}
