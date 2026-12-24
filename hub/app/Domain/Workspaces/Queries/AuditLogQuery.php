<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Queries;

use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Models\AuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\AuditActions;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * El registro de actividad filtrado (0.31.0, A8): por persona (`usr_…`, `ai`, `api` o `system`), por tipo
 * (`AuditActions::GROUPS`) y por fechas en la zona del negocio, de lo más nuevo a lo más viejo con cursor por ID. Usa
 * el modelo `AuditLog` (con el filtro del espacio de trabajo): nunca muestra lo de otro negocio.
 */
final class AuditLogQuery
{
    public const MACHINES = ['ai', 'api', 'system'];

    /**
     * @param  array{user?: string|null, type?: string|null, from?: string|null, to?: string|null}  $filters
     * @return Builder<AuditLog>
     */
    public static function filtered(Workspace $workspace, array $filters): Builder
    {
        $query = AuditLog::query();
        $user = $filters['user'] ?? null;
        if (is_string($user) && $user !== '') {
            match ($user) {
                'ai' => $query->whereNull('user_id')->where(fn (Builder $q) => self::byAi($q)),
                'api' => $query->whereNull('user_id')->where('action', 'like', '%\_by\_api'),
                'system' => $query->whereNull('user_id')->whereNot(fn (Builder $q) => self::byAi($q))->where('action', 'not like', '%\_by\_api'),
                default => $query->where('user_id', PrefixedId::decode(User::ID_PREFIX, $user) ?? '-'),
            };
        }
        $type = $filters['type'] ?? null;
        if (is_string($type) && $type !== '') {
            $actions = AuditActions::inGroup($type);
            if ($type === 'agency_support') {
                // 0.68.0: también lo que hizo quien administra la plataforma desde la cuenta de una persona.
                $query->where(fn (Builder $q) => $q->whereIn('action', $actions)->orWhereIn('user_id', self::supportUsers($workspace))
                    ->orWhereNotNull('impersonator_id'));
            } else {
                $query->whereIn('action', $actions === [] ? ['-'] : $actions);
            }
        }
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        if (is_string($filters['from'] ?? null) && $filters['from'] !== '') {
            $query->where('created_at', '>=', CarbonImmutable::parse($filters['from'], $tz)->startOfDay()->utc());
        }
        if (is_string($filters['to'] ?? null) && $filters['to'] !== '') {
            $query->where('created_at', '<', CarbonImmutable::parse($filters['to'], $tz)->addDay()->startOfDay()->utc());
        }

        return $query;
    }

    /**
     * Una página: `[entradas, siguiente cursor o null]`.
     *
     * @param  array{user?: string|null, type?: string|null, from?: string|null, to?: string|null}  $filters
     * @return array{0: Collection<int, AuditLog>, 1: string|null}
     */
    public static function page(Workspace $workspace, array $filters, ?int $cursor, int $perPage): array
    {
        $rows = self::filtered($workspace, $filters)
            ->when($cursor !== null, fn (Builder $q) => $q->where('id', '<', $cursor))
            ->orderByDesc('id')
            ->limit($perPage + 1)
            ->get();
        $next = $rows->count() > $perPage ? (string) $rows->get($perPage - 1)?->id : null;

        return [$rows->take($perPage)->values(), $next];
    }

    /**
     * Las personas del filtro: el equipo y quien entró como soporte de la agencia o de la plataforma (sin ser del equipo).
     *
     * @return list<array{id: string, name: string, kind: string}>
     */
    public static function people(Workspace $workspace): array
    {
        $members = DB::table('workspace_user')->where('workspace_id', $workspace->id)->pluck('user_id')->all();
        $support = array_values(array_diff(self::supportUsers($workspace), $members));
        $users = User::query()->whereIn('id', [...$members, ...$support])->orderBy('name')->get(['id', 'name']);
        $kinds = self::supportKinds((string) $workspace->id, $support);

        return array_values($users->map(fn (User $u) => [
            'id' => $u->publicId(),
            'name' => (string) $u->name,
            'kind' => match ($kinds[(string) $u->id] ?? null) {
                'platform' => 'platform_support',
                'agency' => 'agency_support',
                default => 'user',
            },
        ])->all());
    }

    /**
     * Por dónde entró como soporte cada persona que tiene una sesión en este espacio de trabajo: `platform` si alguna
     * fue de la plataforma (0.44.0), si no `agency`. Las que no tienen sesión no están.
     *
     * @param  list<string>  $userIds
     * @return array<string, 'agency'|'platform'>
     */
    public static function supportKinds(string $workspaceId, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('support_sessions')->where('workspace_id', $workspaceId)->whereIn('user_id', $userIds)->distinct()->get(['user_id', 'kind']) as $row) {
            $id = (string) $row->user_id;
            $out[$id] = ($out[$id] ?? null) === 'platform' || $row->kind === 'platform' ? 'platform' : 'agency';
        }
        $rest = array_values(array_diff($userIds, array_map(strval(...), array_keys($out))));

        return $out + array_fill_keys($rest === [] ? [] : self::agencyPeople($workspaceId)->whereIn('a.user_id', $rest)->pluck('a.user_id')->map(strval(...))->all(), 'agency');
    }

    /**
     * Quienes son de la agencia que administra este negocio (0.94.0): pueden llevarle una mejora sin haber entrado a su cuenta, y el registro
     * tiene que decir que fue la agencia.
     */
    private static function agencyPeople(string $workspaceId): QueryBuilder
    {
        return DB::table('account_user as a')->join('accounts as c', 'c.id', '=', 'a.account_id')->join('workspaces as w', 'w.account_id', '=', 'a.account_id')
            ->where('w.id', $workspaceId)->where('c.type', AccountType::Agency->value);
    }

    /**
     * Quienes entraron como soporte de la agencia o de la plataforma a este espacio de trabajo, o le llevaron algo desde el panel de la agencia
     * (0.94.0), y no son del equipo.
     *
     * @return list<string>
     */
    public static function supportUsers(Workspace $workspace): array
    {
        $members = fn (QueryBuilder $q): QueryBuilder => $q->from('workspace_user')->select('user_id')->where('workspace_id', $workspace->id);
        $entered = DB::table('support_sessions')->where('workspace_id', $workspace->id)->whereNotIn('user_id', $members)->distinct()->pluck('user_id')->all();
        $touched = self::agencyPeople((string) $workspace->id)->whereNotIn('a.user_id', $members)
            ->whereExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('audit_logs as l')->where('l.workspace_id', $workspace->id)->whereColumn('l.user_id', 'a.user_id'))->pluck('a.user_id')->all();

        return array_values(array_unique(array_map(strval(...), [...$entered, ...$touched])));
    }

    /** @param Builder<AuditLog> $q */
    private static function byAi(Builder $q): void
    {
        // COALESCE: sin la llave, JSON_VALUE es NULL y «no es de la IA» también debe ser cierto.
        $q->whereRaw("COALESCE(JSON_VALUE(changes, '$.origin'), '') = 'ai'")
            ->orWhereRaw("COALESCE(JSON_VALUE(changes, '$.by'), '') = 'ai'")
            ->orWhereRaw("COALESCE(JSON_VALUE(changes, '$.actor'), '') = 'ai'");
    }
}
