<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Actions;

use App\Domain\Billing\Plans\PlanCatalog;
use App\Domain\Workspaces\Data\WorkspaceData;
use App\Domain\Workspaces\Enums\AccountRole;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Crea un espacio de trabajo. Sin cuenta, crea una cuenta directa nueva; con
 * cuenta, exige que la persona sea de la agencia o, en una cuenta directa, dueña
 * de otro espacio de trabajo de esa cuenta.
 */
final class CreateWorkspace
{
    public function __construct(private RecordAuditLog $audit) {}

    public function handle(User $user, WorkspaceData $data, ?Account $account = null): Workspace
    {
        if ($account !== null && ! $this->canCreateIn($user, $account)) {
            throw new AuthorizationException(__('No puedes crear espacios de trabajo en esta cuenta.'));
        }
        if ($account === null && ! $this->canOpenAccount($user)) {
            throw ValidationException::withMessages(['name' => __('Ya tienes :n negocios propios. Para crear otro, pídeselo a quien administra Imagina Growth o créalo dentro de una de tus cuentas.', [
                'n' => (int) config('igr.self_service_accounts'),
            ])]);
        }

        return DB::transaction(function () use ($user, $data, $account): Workspace {
            // La cuenta propia de quien administra la plataforma nace con el plan de la plataforma (S3): sin plan
            // regiría el plan gratuito por defecto.
            $platformPlan = (bool) ($user->getAttributes()['is_platform_admin'] ?? false) && PlanCatalog::ensure(PlanCatalog::platformPlanId())
                ? PlanCatalog::platformPlanId() : null;
            $account ??= Account::query()->create([
                'type' => AccountType::Direct,
                'name' => $data->name,
                'country' => $data->country,
                'billing_email' => $user->email,
                'plan_id' => $platformPlan,
                'status' => 'active',
            ]);

            return $this->createInAccount($account, $data, $user, $user);
        });
    }

    /**
     * Crea el espacio en una cuenta ya resuelta, sin revisar permisos (quien llama ya los revisó). Con $owner, esa
     * persona queda como dueña; sin él (la plataforma crea un cliente), el dueño entra por invitación.
     */
    public function createInAccount(Account $account, WorkspaceData $data, ?User $owner, ?User $actor): Workspace
    {
        return DB::transaction(function () use ($account, $data, $owner, $actor): Workspace {
            $workspace = Workspace::query()->create([
                'account_id' => $account->id,
                'name' => $data->name,
                'slug' => $this->uniqueSlug($account, $data->name),
                'country' => $data->country,
                'timezone' => $data->timezone,
                'currency' => $data->currency,
                'locale' => $data->locale,
                'industry' => $data->industry,
                'settings' => self::defaultSettings($data->country),
                'status' => 'active',
            ]);

            if ($owner !== null) {
                $workspace->users()->attach($owner->id, ['role' => WorkspaceRole::Owner->value]);
            }

            // El nombre del negocio no es un dato personal: con la llave `name` la auditoría lo taparía (0.81.0).
            $this->audit->handle('workspace.created', $workspace, ['business_name' => $workspace->name], $workspace->id, $account->id, $actor?->id);

            return $workspace->refresh();
        });
    }

    /**
     * Sin cuenta, cada espacio abre una cuenta directa nueva con el plan por defecto (y su presupuesto de IA, que paga la
     * plataforma): una persona tiene como mucho `igr.self_service_accounts` de esas cuentas sin un plan asignado
     * (0.67.0, auditoría de seguridad A7/D4). Las que ya tienen un plan elegido por la plataforma no cuentan: un cliente
     * que paga sigue abriendo negocios. Quien administra la plataforma no tiene tope; los clientes de una agencia los
     * crea la agencia en su cuenta.
     */
    private function canOpenAccount(User $user): bool
    {
        $max = (int) config('igr.self_service_accounts', 2);
        if ($max <= 0 || (bool) ($user->getAttributes()['is_platform_admin'] ?? false)) {
            return true;
        }
        $default = PlanCatalog::defaultPlanId();
        $owned = DB::table('workspace_user')
            ->join('workspaces', 'workspaces.id', '=', 'workspace_user.workspace_id')
            ->join('accounts', 'accounts.id', '=', 'workspaces.account_id')
            ->where('workspace_user.user_id', $user->id)
            ->where('workspace_user.role', WorkspaceRole::Owner->value)
            ->where('accounts.type', AccountType::Direct->value)
            ->where(fn ($q) => $q->whereNull('accounts.plan_id')->orWhere('accounts.plan_id', '')
                ->when($default !== null, fn ($q) => $q->orWhere('accounts.plan_id', $default)))
            ->distinct()
            ->count('workspaces.account_id');

        return $owned < $max;
    }

    private function canCreateIn(User $user, Account $account): bool
    {
        $accountRole = $user->accounts()->whereKey($account->id)->first()?->pivot?->getAttribute('role');
        if (in_array($accountRole, [AccountRole::AgencyOwner->value, AccountRole::AgencyMember->value], true)) {
            return true;
        }
        // Ser dueño de un espacio de trabajo solo cuenta en una cuenta directa (0.42.0): en la cuenta de una agencia, el
        // dueño de un cliente no crea espacios de trabajo (los crea la agencia, y los paga ella).
        if ($account->type !== AccountType::Direct) {
            return false;
        }

        return $user->workspaces()
            ->where('workspaces.account_id', $account->id)
            ->wherePivot('role', WorkspaceRole::Owner->value)
            ->exists();
    }

    private function uniqueSlug(Account $account, string $name): string
    {
        $base = Str::slug($name) ?: 'espacio';
        $slug = $base;
        $i = 2;
        while (Workspace::query()->where('account_id', $account->id)->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }

    /**
     * Ajustes por defecto del espacio de trabajo: siempre los más conservadores
     * (cumplimiento.md, regla de diseño).
     *
     * @return array<string, mixed>
     */
    public static function defaultSettings(string $country): array
    {
        return [
            'consent_mode' => 'auto', // según el sitio: estricto con banner, informado sin él (cumplimiento.md §3.3)
            'early_capture' => false,
            'attribution' => ['click_days' => 5, 'open_days' => 1, 'count_opens' => false],
            'frequency' => ['marketing_per_day' => 1, 'marketing_per_week' => 3, 'one_channel_per_week' => false],
            'abandoned_cart_minutes' => 45,
            'default_phone_country' => $country,
        ];
    }
}
