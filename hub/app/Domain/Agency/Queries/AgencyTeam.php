<?php

declare(strict_types=1);

namespace App\Domain\Agency\Queries;

use App\Domain\Agency\Alerts\AgencyPeople;
use App\Domain\Agency\Support\AgencyHome;
use App\Domain\Api\Models\ApiClient;
use App\Domain\Workspaces\Enums\AccountRole;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Invitation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Pii\Pii;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Agencia → Equipo (0.87.0, modulos.md M22): quién entra a los negocios de todos los clientes de cada agencia de quien mira, con su perfil,
 * de qué equipos es además, y a quién quitaron de un equipo y todavía entra (`AgencyPeople::gone`). Las invitaciones, por dónde se invita y
 * las claves de la API que dejó creadas cada quien salen solo para el dueño de la agencia; el resto las ve con los correos tapados.
 * Cuesta lo mismo con diez clientes que con cien.
 */
final class AgencyTeam
{
    /** Cuántos días se sigue mostrando una invitación vencida, como en «Equipo». */
    public const EXPIRED_DAYS = 30;

    /**
     * @param  list<string>  $accountIds  cuentas de agencia de quien mira
     * @return list<array<string, mixed>>
     */
    public function handle(User $viewer, array $accountIds): array
    {
        $rows = DB::table('account_user')->whereIn('account_id', $accountIds)->get(['account_id', 'user_id', 'role'])->groupBy('account_id');
        $ids = array_values($rows->flatten(1)->pluck('user_id')->map(fn ($id) => (string) $id)->unique()->all());
        $users = User::query()->whereIn('id', $ids)->get()->keyBy('id');
        $workspaces = Workspace::query()->whereIn('account_id', $accountIds)->orderBy('name')->orderBy('id')->get(['id', 'account_id', 'name', 'closed_at']);
        [$teams, $owners] = self::teams($workspaces->whereNull('closed_at'), $ids);

        $out = [];
        foreach (DB::table('accounts')->whereIn('id', $accountIds)->orderBy('name')->orderBy('id')->get(['id', 'name']) as $account) {
            $id = (string) $account->id;
            $roles = [];
            foreach ($rows->get($id) ?? [] as $row) {
                $roles[(string) $row->user_id] = AccountRole::from((string) $row->role);
            }
            $canManage = ($roles[$viewer->id] ?? null) === AccountRole::AgencyOwner;
            $own = $workspaces->where('account_id', $id);
            $open = $own->whereNull('closed_at');
            $bosses = array_keys($roles, AccountRole::AgencyOwner, true);
            $gone = AgencyPeople::gone($id);
            $keys = $canManage ? self::keys($open, array_keys($roles)) : [];
            $people = [];
            foreach ($roles as $userId => $role) {
                $user = $users->get($userId);
                if (! $user instanceof User) {
                    continue;
                }
                $left = $gone[$userId] ?? null;
                $people[] = [
                    'id' => $user->publicId(),
                    'name' => $user->name,
                    'email' => $canManage || $user->id === $viewer->id ? $user->email : Pii::maskEmail($user->email),
                    'role' => $role->short(),
                    'only_owner' => $bosses === [$userId],
                    'two_factor_enabled' => $user->hasTwoFactorEnabled(),
                    'last_login_at' => $user->getAttribute('last_login_at')?->toIso8601String(),
                    'teams' => array_values($open->filter(fn (Workspace $w) => isset($teams[$userId][$w->id]))->map(fn (Workspace $w) => [
                        'id' => $w->publicId(), 'name' => $w->name, 'role' => $teams[$userId][$w->id], 'only_owner' => ($owners[$w->id] ?? []) === [$userId],
                    ])->all()),
                    'removed' => $left === null ? null : [
                        'at' => CarbonImmutable::parse($left['at'], 'UTC')->toIso8601String(),
                        'business' => (string) $own->firstWhere('id', $left['workspace_id'])?->name,
                        'by_you' => $left['by'] === $viewer->id,
                    ],
                    'keys' => $keys[$userId] ?? [],
                ];
            }
            usort($people, fn (array $a, array $b) => [$a['role'] === 'owner' ? 0 : 1, mb_strtolower($a['name']), $a['id']] <=> [$b['role'] === 'owner' ? 0 : 1, mb_strtolower($b['name']), $b['id']]);
            $home = $canManage ? AgencyHome::toInvite($id, $viewer->id) : null;
            $out[] = [
                'id' => 'acc_'.$id,
                'name' => (string) $account->name,
                'can_manage' => $canManage,
                'owners' => array_values(array_map(fn (array $p) => $p['name'], array_filter($people, fn (array $p) => $p['role'] === 'owner'))),
                'businesses' => $open->count(),
                'invite_to' => $home?->name,
                'people' => $people,
                'invitations' => $canManage ? self::invitations($own) : [],
            ];
        }

        return $out;
    }

    /**
     * En qué equipos está cada quien y quiénes son los dueños de cada negocio.
     *
     * @param  Collection<int, Workspace>  $open
     * @param  list<string>  $userIds
     * @return array{0: array<string, array<string, string>>, 1: array<string, list<string>>}
     */
    private static function teams(Collection $open, array $userIds): array
    {
        $teams = [];
        $owners = [];
        foreach (DB::table('workspace_user')->whereIn('workspace_id', $open->pluck('id')->all())
            ->where(fn ($q) => $q->whereIn('user_id', $userIds)->orWhere('role', WorkspaceRole::Owner->value))->get(['workspace_id', 'user_id', 'role']) as $row) {
            $teams[(string) $row->user_id][(string) $row->workspace_id] = (string) $row->role;
            if ($row->role === WorkspaceRole::Owner->value) {
                $owners[(string) $row->workspace_id][] = (string) $row->user_id;
            }
        }

        return [$teams, $owners];
    }

    /**
     * Las claves de la API que creó cada quien y todavía sirven. Son del negocio y no de la persona (modulos.md M19), así que quitarle el acceso
     * no las apaga: el dueño tiene que saberlo.
     *
     * @param  Collection<int, Workspace>  $open
     * @param  list<string>  $userIds
     * @return array<string, list<array{id: string, business: string, count: int}>>
     */
    private static function keys(Collection $open, array $userIds): array
    {
        $rows = ApiClient::withoutWorkspaceScope()->whereIn('workspace_id', $open->pluck('id')->all())->whereIn('created_by', $userIds)
            ->whereNull('oauth_client_id')->whereNull('revoked_at')
            ->whereHas('tokens', fn ($q) => $q->where(fn ($t) => $t->whereNull('expires_at')->orWhere('expires_at', '>', now())))
            ->toBase()->groupBy('created_by', 'workspace_id')->get(['created_by', 'workspace_id', DB::raw('COUNT(*) AS n')]);
        $out = [];
        foreach ($open as $workspace) {
            foreach ($rows->where('workspace_id', $workspace->id) as $row) {
                $out[(string) $row->created_by][] = ['id' => $workspace->publicId(), 'business' => $workspace->name, 'count' => (int) $row->n];
            }
        }

        return $out;
    }

    /**
     * Las que, al aceptarse, abren los negocios de todos los clientes.
     *
     * @param  Collection<int, Workspace>  $own
     * @return list<array<string, mixed>>
     */
    private static function invitations(Collection $own): array
    {
        return array_values(Invitation::withoutWorkspaceScope()->whereIn('workspace_id', $own->pluck('id')->all())->whereNotNull('account_role')->whereNull('accepted_at')
            ->where('expires_at', '>', now()->subDays(self::EXPIRED_DAYS))->orderByDesc('created_at')->get()
            ->map(fn (Invitation $i) => self::invitation($i, (string) $own->firstWhere('id', $i->workspace_id)?->name))->all());
    }

    /** @return array{id: string, email: string, role: 'owner'|'member', business: string, by: string|null, expires_at: string, expired: bool} `by`: quién la mandó */
    public static function invitation(Invitation $i, string $business): array
    {
        return [
            'id' => $i->publicId(),
            'email' => $i->email,
            'role' => AccountRole::from((string) $i->account_role)->short(),
            'business' => $business,
            'by' => $i->invited_by !== null ? PrefixedId::encode(User::ID_PREFIX, $i->invited_by) : null,
            'expires_at' => $i->expires_at->toIso8601String(),
            'expired' => ! $i->expires_at->isFuture(),
        ];
    }
}
