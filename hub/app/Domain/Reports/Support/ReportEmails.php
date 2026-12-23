<?php

declare(strict_types=1);

namespace App\Domain\Reports\Support;

use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceOwners;
use App\Support\Pii\Pii;
use Illuminate\Support\Collection;

/**
 * **La** regla de a quién le llegan los informes por correo (0.84.0): a quienes les llega lo del dueño (`WorkspaceOwners`), menos los
 * que apagaron ese informe. Cada quien cambia solo lo suyo, en Informes; se guarda en `workspace_user.notifications` y sin nada
 * guardado llega, como siempre.
 */
final class ReportEmails
{
    /** Los informes que se apagan y la clave con que se guardan. */
    public const KEYS = ['monthly' => 'monthly_report', 'weekly' => 'weekly_report'];

    /** @return Collection<int, User> */
    public static function recipients(Workspace $workspace, string $report): Collection
    {
        return WorkspaceOwners::users($workspace)->filter(fn (User $u) => self::on($u, self::KEYS[$report]))->values();
    }

    /**
     * Los de esta persona, prendidos o apagados; null si a ella no le llegan.
     *
     * @return array{monthly: bool, weekly: bool}|null
     */
    public static function of(Workspace $workspace, ?User $user): ?array
    {
        $me = $user === null ? null : WorkspaceOwners::users($workspace)->firstWhere('id', $user->id);

        return $me === null ? null : ['monthly' => self::on($me, self::KEYS['monthly']), 'weekly' => self::on($me, self::KEYS['weekly'])];
    }

    /** Prende o apaga un informe para esa persona, sin tocar lo demás que tenga guardado. */
    public static function set(Workspace $workspace, User $user, string $report, bool $on): void
    {
        $me = WorkspaceOwners::users($workspace)->firstWhere('id', $user->id);
        $workspace->users()->updateExistingPivot($user->id, ['notifications' => json_encode([self::KEYS[$report] => $on] + ($me === null ? [] : self::saved($me)), JSON_THROW_ON_ERROR)]);
    }

    /**
     * Lo que muestra Informes: a quién le llega cada uno (enmascarado) y los de esta persona.
     *
     * @return array{recipients: array{monthly: array{count: int, masked: list<string>}, weekly: array{count: int, masked: list<string>}}, emails: array{monthly: bool, weekly: bool}|null}
     */
    public static function present(Workspace $workspace, ?User $user): array
    {
        $masked = function (string $report) use ($workspace): array {
            $people = self::recipients($workspace, $report);

            return ['count' => $people->count(), 'masked' => array_values($people->map(fn (User $u) => Pii::maskEmail((string) $u->email))->all())];
        };

        return ['recipients' => ['monthly' => $masked('monthly'), 'weekly' => $masked('weekly')], 'emails' => self::of($workspace, $user)];
    }

    private static function on(User $user, string $key): bool
    {
        return (self::saved($user)[$key] ?? true) !== false;
    }

    /** @return array<string, mixed> */
    private static function saved(User $user): array
    {
        $saved = json_decode((string) $user->getRelationValue('pivot')?->getAttribute('notifications'), true);

        return is_array($saved) ? $saved : [];
    }
}
