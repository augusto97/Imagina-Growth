<?php

declare(strict_types=1);

namespace App\Domain\Agency\Alerts;

use App\Domain\Workspaces\Enums\AccountType;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * A quién de una agencia se le cuenta lo de sus clientes (0.87.0): a la gente de la cuenta (`account_user`), tal como está en este
 * momento, menos quien ya salió del equipo.
 *
 * Salir del equipo y dejar de entrar a los clientes son dos cosas. Desde la 0.87.0 quien quita a alguien decide las dos (`ChangeAgencyTeam`),
 * pero a quien quitaron antes le quedó el acceso, y también a quien quita el dueño de un cliente, que no lo puede tocar. Por eso se mira además
 * el registro: salió quien ya no es del equipo de ningún negocio de la agencia, o a quien quitaron del propio de la agencia (el primero de la
 * cuenta), y después nadie lo volvió a invitar, ni le cambió el perfil, ni decidió que siguiera entrando (`account_user.updated_at`). Quien
 * nunca fue del equipo de ninguno y entra por la agencia sí es de ella.
 *
 * A esa gente no se le quita nada sola: Agencia → Equipo la muestra (`gone`) y el dueño de la agencia decide.
 */
final class AgencyPeople
{
    /** @return list<AgencyPerson> vacío si la cuenta no es de una agencia */
    public static function of(string $accountId): array
    {
        $now = self::now($accountId);
        if ($now === null) {
            return [];
        }
        [$people, $open, $roles, $gone] = $now;
        $out = [];
        foreach ($people as $person) {
            $id = (string) $person->id;
            if (isset($gone[$id])) {
                continue;
            }
            $mine = $roles[$id] ?? [];
            $home = array_values(array_filter($open, fn (string $ws): bool => isset($mine[$ws])))[0] ?? $open[0];
            $out[] = new AgencyPerson($id, (string) $person->email, AgencyNotices::read($person->notices), $home, $mine);
        }

        return $out;
    }

    /**
     * Quienes salieron del equipo y todavía entran a los clientes: de qué negocio, cuándo y quién los quitó (null si salió por su cuenta o ya no
     * se sabe).
     *
     * @return array<string, array{workspace_id: string, at: string, by: string|null}> por ID de la persona
     */
    public static function gone(string $accountId): array
    {
        $gone = self::now($accountId)[3] ?? [];
        if ($gone === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('audit_logs')->where('account_id', $accountId)->whereIn('action', ['member.removed', 'member.left'])
            ->whereIn('subject_id', array_map('strval', array_keys($gone)))->orderBy('id')->get(['subject_id', 'workspace_id', 'user_id', 'created_at']) as $row) {
            $id = (string) $row->subject_id;
            if ((string) $row->workspace_id === $gone[$id][0] && (string) $row->created_at === $gone[$id][1]) {
                $out[$id] = ['workspace_id' => $gone[$id][0], 'at' => $gone[$id][1], 'by' => $row->user_id === null || (string) $row->user_id === $id ? null : (string) $row->user_id];
            }
        }

        return $out;
    }

    /**
     * La gente de la agencia, sus negocios abiertos, en cuáles está cada quien y quién ya salió (de dónde y cuándo).
     *
     * @return array{0: Collection<int, stdClass>, 1: list<string>, 2: array<string, array<string, string>>, 3: array<string, array{0: string, 1: string}>}|null
     */
    private static function now(string $accountId): ?array
    {
        if (! DB::table('accounts')->where('id', $accountId)->where('type', AccountType::Agency->value)->exists()) {
            return null;
        }
        $people = DB::table('account_user')->join('users', 'users.id', '=', 'account_user.user_id')->where('account_user.account_id', $accountId)
            ->orderBy('users.id')->get(['users.id', 'users.email', 'account_user.notices', 'account_user.created_at', 'account_user.updated_at']);
        $open = array_values(DB::table('workspaces')->where('account_id', $accountId)->whereNull('closed_at')->orderBy('created_at')->orderBy('id')->pluck('id')->map(fn ($id) => (string) $id)->all());
        if ($people->isEmpty() || $open === []) {
            return null;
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
        $gone = [];
        foreach ($people as $person) {
            $id = (string) $person->id;
            $from = self::left($roles[$id] ?? [], $exits[$id] ?? [], $open[0], max((string) $person->created_at, (string) $person->updated_at));
            if ($from !== null) {
                $gone[$id] = $from;
            }
        }

        return [$people, $open, $roles, $gone];
    }

    /**
     * De dónde y cuándo salió, si cuenta como alguien que ya no está; null si sigue. Entre varias salidas, la del negocio propio; si no, la última.
     *
     * @param  array<string, string>  $roles  donde sigue
     * @param  array<string, string>  $exits  de dónde salió y cuándo
     * @param  string  $own  el negocio propio de la agencia
     * @param  string  $since  la última vez que la invitaron a la agencia, le cambiaron el perfil en ella o decidieron que siguiera
     * @return array{0: string, 1: string}|null
     */
    private static function left(array $roles, array $exits, string $own, string $since): ?array
    {
        $found = null;
        foreach ($exits as $workspaceId => $at) {
            if (isset($roles[$workspaceId]) || $at < $since || ($roles !== [] && $workspaceId !== $own)) {
                continue;
            }
            if ($workspaceId === $own) {
                return [$workspaceId, $at];
            }
            if ($found === null || $at > $found[1]) {
                $found = [$workspaceId, $at];
            }
        }

        return $found;
    }
}
