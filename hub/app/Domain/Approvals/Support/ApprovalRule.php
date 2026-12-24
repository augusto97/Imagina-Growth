<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Support;

use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * «Toda campaña necesita aprobación» (0.94.0, docs/diseno/para-la-agencia.md §3), apagada de fábrica, y de quién. Vive en
 * `settings.campaign_approval`: `{required, users, guest, since, by}`; `guest` es alguien sin cuenta y va cifrado.
 *
 * Aprueban siempre los dueños del negocio que no son de la agencia, y además quien se diga. Si nadie de ellos queda, se le puede pedir a
 * cualquiera: una campaña no se puede quedar sin quién la apruebe.
 *
 * @phpstan-import-type Member from ApprovalPeople
 */
final class ApprovalRule
{
    public const KEY = 'campaign_approval';

    public static function required(Workspace $workspace): bool
    {
        return $workspace->setting(self::KEY.'.required', false) === true;
    }

    /** ¿Esta persona puede aprobar dentro de la app? */
    public static function approves(Workspace $workspace, string $userId): bool
    {
        return in_array($userId, self::approvers($workspace), true);
    }

    /**
     * @param  list<Member>|null  $team
     * @return list<string> las personas del equipo que pueden aprobar: los dueños y quien se dijo, si siguen ahí
     */
    public static function approvers(Workspace $workspace, ?array $team = null): array
    {
        $team ??= ApprovalPeople::team($workspace);

        return array_values(array_unique([...ApprovalPeople::owners($team), ...self::chosen($workspace, $team)]));
    }

    /**
     * @param  list<Member>  $team
     * @return list<string> las que alguien eligió, si siguen en el equipo
     */
    public static function chosen(Workspace $workspace, array $team): array
    {
        return array_values(array_intersect(array_map(strval(...), (array) $workspace->setting(self::KEY.'.users', [])), array_column($team, 'id')));
    }

    /** @return array{name: string, channel: string, contact: string}|null la persona sin cuenta que aprueba */
    public static function guest(Workspace $workspace): ?array
    {
        $sealed = $workspace->setting(self::KEY.'.guest');
        if (! is_string($sealed) || $sealed === '') {
            return null;
        }
        try {
            $guest = json_decode(Crypt::decryptString($sealed), true);
        } catch (DecryptException) {
            return null;
        }

        return is_array($guest) && isset($guest['name'], $guest['channel'], $guest['contact'])
            ? ['name' => (string) $guest['name'], 'channel' => (string) $guest['channel'], 'contact' => (string) $guest['contact']] : null;
    }

    /** ¿Se le puede pedir a esta persona? Con la regla prendida, solo a quien aprueba en este negocio. */
    public static function accepts(Workspace $workspace, Approver $to): bool
    {
        if (! self::required($workspace)) {
            return true;
        }
        $people = self::approvers($workspace);
        $guest = self::guest($workspace);

        return ($people === [] && $guest === null)
            || ($to->userId !== null ? in_array($to->userId, $people, true) : $guest !== null && $guest['contact'] === $to->contact);
    }

    /**
     * Los nombres de quienes aprueban, para decir a quién pedírsela.
     *
     * @return list<string>
     */
    public static function names(Workspace $workspace): array
    {
        $team = ApprovalPeople::team($workspace);
        $ids = self::approvers($workspace, $team);
        $names = array_values(array_column(array_filter($team, fn (array $m): bool => in_array($m['id'], $ids, true)), 'name'));
        $guest = self::guest($workspace);

        return $guest === null ? $names : [...$names, $guest['name']];
    }

    /** ¿Quien aprueba es esta persona? La que se nombró en el pedido o, con la regla prendida, cualquiera que aprueba en este negocio. */
    public static function answers(Workspace $workspace, ?ApprovalRequest $request, string $userId): bool
    {
        return ($request !== null && $request->approver_id === $userId) || (self::required($workspace) && self::approves($workspace, $userId));
    }
}
