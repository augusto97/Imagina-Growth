<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Actions;

use App\Domain\Agency\Support\AgencyAccess;
use App\Domain\Agency\Support\AgencyHome;
use App\Domain\Agency\Support\SupportSessions;
use App\Domain\Api\Actions\IssueApiToken;
use App\Domain\Api\Models\ApiClient;
use App\Domain\Inbox\Models\PushSubscription;
use App\Domain\Workspaces\Enums\AccountRole;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Jobs\ReleaseAgencyMember;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\Invitation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * **La** puerta del acceso a los negocios de todos los clientes de una agencia (`account_user`, 0.87.0, modulos.md M01 y M22): darlo,
 * cambiar el perfil, quitarlo y decidir que alguien lo conserve. Hasta la 0.86.0 a quien se quitaba en «Equipo» le quedaba, porque el equipo
 * de un negocio (`workspace_user`) y la agencia son dos listas y nada tocaba la segunda.
 *
 * - Solo en cuentas de agencia. Lo hace el **dueño de la agencia** (`agency_owner`); la plataforma, por `byPlatform`; y una invitación que lo
 *   trae, al aceptarse (`fromInvitation`). Si la plataforma la vuelve un negocio normal, se le quita a todos (`closeByPlatform`).
 * - **Nunca queda sin dueño**, tampoco si dos dueños se quitan a la vez: todo pasa con la cuenta bloqueada y con los perfiles leídos dentro
 *   de ese bloqueo. La plataforma sí la puede dejar sin dueño: ella la creó y la cobra.
 * - **Quitar es quitar**: se va el acceso, sus avisos del celular y del navegador en los negocios donde entraba sin ser del equipo, sus
 *   entradas de soporte abiertas, los Claude que conectó ahí y las invitaciones pendientes que se lo devolverían o que mandó para que otra
 *   persona entre a todos los clientes. Lo que pudo quedar a su nombre en cada cliente sale en `ReleaseAgencyMember`. Donde es del equipo no se
 *   toca nada: eso se decide en «Equipo» de ese negocio.
 *
 * Quien cambie el equipo de un negocio y la agencia en la misma transacción llama primero a `lock`: la cuenta y después el negocio, siempre
 * en ese orden, para que dos personas a la vez no se esperen entre ellas.
 */
final class ChangeAgencyTeam
{
    public function __construct(
        private readonly RecordAuditLog $audit,
        private readonly SupportSessions $sessions,
        private readonly IssueApiToken $tokens,
    ) {}

    /** Se lo da a alguien que todavía no lo tiene. */
    public function give(Account $account, User $person, AccountRole $role, User $by): void
    {
        $this->asOwner($account, $by, function (array $roles) use ($account, $person, $role, $by): void {
            if (isset($roles[(string) $person->id])) {
                throw ValidationException::withMessages(['email' => __(':name ya entra a los negocios de todos tus clientes. Si quieres, cámbiale el perfil en la lista.', ['name' => $person->name])]);
            }
            $this->add($account, $person, $role, (string) $by->id);
        });
    }

    /** Dueño de la agencia o equipo de la agencia. */
    public function change(Account $account, User $person, AccountRole $role, User $by): void
    {
        $this->asOwner($account, $by, function (array $roles) use ($account, $person, $role, $by): void {
            $current = $roles[(string) $person->id] ?? abort(404);
            if ($current === $role->value) {
                return;
            }
            if ($role !== AccountRole::AgencyOwner) {
                self::keepAnOwner($roles, $person, $by, change: true);
            }
            $this->write($account, $person, ['role' => $role->value]);
            $this->audit->handle('account.member_role_changed', $person, ['email' => $person->email, 'from' => $current, 'to' => $role->value], AgencyHome::own($account->id)?->id, $account->id, $by->id);
        });
    }

    /** Deja de entrar a los negocios de los clientes. En los que es del equipo, sigue. */
    public function remove(Account $account, User $person, User $by): void
    {
        $this->asOwner($account, $by, function (array $roles) use ($account, $person, $by): void {
            $current = $roles[(string) $person->id] ?? abort(404);
            self::keepAnOwner($roles, $person, $by);
            $home = AgencyHome::own($account->id)?->id; // antes de quitarla: sin el acceso, su propio negocio parecería de un cliente
            $this->take($account, $person);
            $this->audit->handle('account.member_removed', $person, ['email' => $person->email, 'account_role' => $current], $home, $account->id, $by->id);
        });
    }

    /**
     * Salió del equipo y el dueño de la agencia decidió que siga entrando a los clientes: deja de contar como alguien que salió
     * (`AgencyPeople`), así que también le siguen llegando los avisos de la agencia.
     */
    public function keep(Account $account, User $person, User $by): void
    {
        $this->asOwner($account, $by, function (array $roles) use ($account, $person, $by): void {
            $current = $roles[(string) $person->id] ?? abort(404);
            $this->write($account, $person, []);
            $this->audit->handle('account.member_kept', $person, ['email' => $person->email, 'account_role' => $current], AgencyHome::own($account->id)?->id, $account->id, $by->id);
        });
    }

    /**
     * Al aceptar una invitación que lo trae. Una invitación vieja no baja a un dueño: quien ya entra se queda con el perfil mayor y cuenta
     * como invitado otra vez. Si la cuenta dejó de ser de una agencia, no da nada. En el registro queda quien invitó.
     */
    public function fromInvitation(Account $account, User $person, AccountRole $role, ?string $inviterId): void
    {
        DB::transaction(function () use ($account, $person, $role, $inviterId): void {
            $roles = $this->lock($account->id);
            if ($roles === null) {
                return;
            }
            $current = $roles[(string) $person->id] ?? null;
            if ($current === null) {
                $this->add($account, $person, $role, $inviterId);

                return;
            }
            $raised = $role === AccountRole::AgencyOwner && $current !== $role->value;
            $this->write($account, $person, $raised ? ['role' => $role->value] : []);
            if ($raised) {
                $this->audit->handle('account.member_role_changed', $person, ['email' => $person->email, 'from' => $current, 'to' => $role->value], AgencyHome::own($account->id)?->id, $account->id, $inviterId);
            }
        });
    }

    /**
     * Plataforma → Clientes (0.67.1): el perfil en la agencia sigue al que le pusieron en el negocio (`ChangeMemberRole::byPlatform`). No da
     * el acceso a quien no lo tenía y sí puede dejar la agencia sin dueño.
     */
    public function byPlatform(Account $account, User $person, ?AccountRole $role, User $actor): void
    {
        DB::transaction(function () use ($account, $person, $role, $actor): void {
            $current = $this->lock($account->id)[(string) $person->id] ?? null;
            if ($current === null || $current === $role?->value) {
                return;
            }
            if ($role === null) {
                $this->take($account, $person);
                $this->audit->handle('account.member_removed', $person, ['email' => $person->email, 'account_role' => $current, 'by' => 'platform'], null, $account->id, $actor->id);

                return;
            }
            $this->write($account, $person, ['role' => $role->value]);
            $this->audit->handle('account.member_role_changed', $person, ['email' => $person->email, 'from' => $current, 'to' => $role->value, 'by' => 'platform'], null, $account->id, $actor->id);
        });
    }

    /**
     * Plataforma → Clientes: la cuenta pasa de «Agencia» a «Negocio», así que ya nadie entra por la agencia. Se llama en la transacción que
     * cambia el tipo y antes de cambiarlo: después ninguna pantalla mostraría ese acceso. Ningún negocio puede quedar sin quien lo maneje.
     */
    public function closeByPlatform(Account $account, User $actor): void
    {
        DB::transaction(function () use ($account, $actor): void {
            $roles = $this->lock($account->id) ?? [];
            if ($roles === []) {
                return;
            }
            $alone = Workspace::query()->where('account_id', $account->id)->whereNull('closed_at')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('workspace_user')->whereColumn('workspace_user.workspace_id', 'workspaces.id')
                    ->whereIn('workspace_user.role', [WorkspaceRole::Owner->value, WorkspaceRole::Admin->value]))
                ->orderBy('name')->pluck('name')->map(fn ($name) => (string) $name)->all();
            if ($alone !== []) {
                $names = [...array_slice($alone, 0, 3), ...(count($alone) > 3 ? [__(':n más', ['n' => count($alone) - 3])] : [])];
                throw ValidationException::withMessages(['type' => __('Hoy a :names solo se entra por la agencia. Antes de cambiar el tipo, invita ahí a alguien como dueño o administrador.', ['names' => Arr::join($names, ', ', ' '.__('y').' ')])]);
            }
            foreach (User::query()->whereKey(array_map('strval', array_keys($roles)))->orderBy('id')->get() as $person) {
                $this->byPlatform($account, $person, null, $actor);
            }
        });
    }

    /**
     * Bloquea la cuenta hasta que termine la transacción y devuelve el perfil de cada persona de la agencia, leído dentro del bloqueo.
     *
     * @return array<string, string>|null por ID de la persona; null si la cuenta no es de una agencia
     */
    public function lock(string $accountId): ?array
    {
        $type = DB::table('accounts')->where('id', $accountId)->lockForUpdate()->value('type');
        if ($type !== AccountType::Agency->value) {
            return null;
        }
        $roles = [];
        foreach (DB::table('account_user')->where('account_id', $accountId)->lockForUpdate()->get(['user_id', 'role']) as $row) {
            $roles[(string) $row->user_id] = (string) $row->role;
        }

        return $roles;
    }

    /** @param  callable(array<string, string>): void  $do */
    private function asOwner(Account $account, User $by, callable $do): void
    {
        DB::transaction(function () use ($account, $by, $do): void {
            $roles = $this->lock($account->id) ?? [];
            // Se mira aquí adentro: a quien lo pide lo pudieron quitar mientras esperaba.
            if (($roles[(string) $by->id] ?? null) !== AccountRole::AgencyOwner->value) {
                throw new AuthorizationException(__('Solo el dueño de la agencia puede cambiar esto.'));
            }
            $do($roles);
        });
    }

    /** @param  array<string, string>  $roles */
    private static function keepAnOwner(array $roles, User $person, User $by, bool $change = false): void
    {
        $owners = array_keys($roles, AccountRole::AgencyOwner->value, true);
        if ($owners !== [(string) $person->id]) {
            return;
        }
        $self = $person->id === $by->id;
        throw ValidationException::withMessages([$change ? 'role' : 'member' => match (true) {
            $self && $change => __('Eres la única persona dueña de la agencia. Antes de cambiar tu perfil, haz dueña a otra en Agencia → Equipo.'),
            $self => __('Eres la única persona dueña de la agencia. Antes de quitarte el acceso, haz dueña a otra en Agencia → Equipo.'),
            default => __(':name es la única persona dueña de la agencia. Antes, haz dueña a otra en Agencia → Equipo.', ['name' => $person->name]),
        }]);
    }

    private function add(Account $account, User $person, AccountRole $role, ?string $actorId): void
    {
        DB::table('account_user')->insert(['account_id' => $account->id, 'user_id' => $person->id, 'role' => $role->value, 'created_at' => now(), 'updated_at' => self::from()]);
        AgencyAccess::forget($person);
        $this->audit->handle('account.member_added', $person, ['email' => $person->email, 'account_role' => $role->value], AgencyHome::own($account->id)?->id, $account->id, $actorId);
    }

    /** @param  array<string, string>  $values */
    private function write(Account $account, User $person, array $values): void
    {
        DB::table('account_user')->where('account_id', $account->id)->where('user_id', $person->id)->update($values + ['updated_at' => self::from()]);
        AgencyAccess::forget($person);
    }

    /** Desde cuándo cuenta: un segundo después de ahora, porque `AgencyPeople` compara con salidas que se guardan con precisión de segundos. */
    private static function from(): \DateTimeInterface
    {
        return now()->addSecond();
    }

    private function take(Account $account, User $person): void
    {
        DB::table('account_user')->where('account_id', $account->id)->where('user_id', $person->id)->delete();
        AgencyAccess::forget($person);
        $all = array_values(DB::table('workspaces')->where('account_id', $account->id)->pluck('id')->map(fn ($id) => (string) $id)->all());
        $team = DB::table('workspace_user')->where('user_id', $person->id)->whereIn('workspace_id', $all)->pluck('workspace_id')->map(fn ($id) => (string) $id)->all();
        $outside = array_values(array_diff($all, $team));

        PushSubscription::withoutWorkspaceScope()->where('user_id', $person->id)->whereIn('workspace_id', $outside)->delete();
        $this->sessions->closeFor((string) $person->id, $all);
        foreach (ApiClient::withoutWorkspaceScope()->where('user_id', $person->id)->whereIn('workspace_id', $outside)->whereNull('revoked_at')->get() as $client) {
            $this->tokens->revoke($client);
        }
        // Un enlace viejo que todavía sirve le devolvería el acceso, o se lo daría a alguien que solo esta persona escogió.
        Invitation::withoutWorkspaceScope()->whereIn('workspace_id', $all)->whereNull('accepted_at')->whereNotNull('account_role')
            ->where(fn ($q) => $q->where('email', mb_strtolower((string) $person->email))->orWhere('invited_by', $person->id))->delete();
        ReleaseAgencyMember::dispatch($account->id, (string) $person->id)->afterCommit();
    }
}
