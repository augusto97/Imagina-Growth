<?php

declare(strict_types=1);

namespace App\Domain\Agency\Alerts;

use App\Domain\Workspaces\Enums\AccountType;
use Illuminate\Support\Facades\DB;

/**
 * A quién de una agencia se le cuenta lo de sus clientes (0.87.0): a la gente de la cuenta (`account_user`), tal como está en este
 * momento, menos quien ya salió.
 *
 * A quien se quita en «Equipo» le queda la cuenta de la agencia (`ChangeMemberRole::handle` no la toca), así que se mira también el
 * registro: salió quien ya no es del equipo de ningún negocio de la agencia, o a quien quitaron del propio de la agencia (el primero de la
 * cuenta), y no la han vuelto a invitar después (`account_user.updated_at`). Quien nunca fue del equipo de ninguno y entra por la agencia sí
 * es de ella.
 */
final class AgencyPeople
{
    /** @return list<AgencyPerson> vacío si la cuenta no es de una agencia */
    public static function of(string $accountId): array
    {
        if (! DB::table('accounts')->where('id', $accountId)->where('type', AccountType::Agency->value)->exists()) {
            return [];
        }
        $people = DB::table('account_user')->join('users', 'users.id', '=', 'account_user.user_id')->where('account_user.account_id', $accountId)
            ->orderBy('users.id')->get(['users.id', 'users.email', 'account_user.notices', 'account_user.created_at', 'account_user.updated_at']);
        $open = DB::table('workspaces')->where('account_id', $accountId)->whereNull('closed_at')->orderBy('created_at')->orderBy('id')->pluck('id')->map(fn ($id) => (string) $id)->all();
        if ($people->isEmpty() || $open === []) {
            return [];
        }
        $ids = $people->pluck('id')->map(fn ($id) => (string) $id)->all();
        $roles = [];
        foreach (DB::table('workspace_user')->whereIn('user_id', $ids)->whereIn('workspace_id', $open)->get(['user_id', 'workspace_id', 'role']) as $row) {
            $roles[(string) $row->user_id][(string) $row->workspace_id] = (string) $row->role;
        }
        $exits = [];
        foreach (DB::table('audit_logs')->where('account_id', $accountId)->whereIn('action', ['member.removed', 'member.left'])->whereIn('subject_id', $ids)
            ->groupBy('subject_id', 'workspace_id')->get(['subject_id', 'workspace_id', DB::raw('MAX(created_at) AS last_at')]) as $row) {
            $exits[(string) $row->subject_id][(string) $row->workspace_id] = (string) $row->last_at;
        }

        $out = [];
        foreach ($people as $person) {
            $id = (string) $person->id;
            $mine = $roles[$id] ?? [];
            if (self::left($mine, $exits[$id] ?? [], $open[0], max((string) $person->created_at, (string) $person->updated_at))) {
                continue;
            }
            $home = array_values(array_filter($open, fn (string $ws): bool => isset($mine[$ws])))[0] ?? $open[0];
            $out[] = new AgencyPerson($id, (string) $person->email, AgencyNotices::read($person->notices), $home, $mine);
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $roles  donde sigue
     * @param  array<string, string>  $exits  de dónde salió y cuándo
     * @param  string  $own  el negocio propio de la agencia
     * @param  string  $since  la última vez que la invitaron a la agencia o le cambiaron el rol en ella
     */
    private static function left(array $roles, array $exits, string $own, string $since): bool
    {
        foreach ($exits as $workspaceId => $at) {
            if (! isset($roles[$workspaceId]) && $at >= $since && ($roles === [] || $workspaceId === $own)) {
                return true;
            }
        }

        return false;
    }
}
