<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A quién le llega todo lo de una cuenta (0.96.0): «lo de ventas@, al equipo de Ventas». Es una regla del reparto de siempre (`InboxRouting`) que
 * solo mira por dónde entró, así que se ve y se cambia también en Ajustes de la bandeja. Queda de primera: gana la primera que cumple, y con otra
 * por delante no pasaría lo que dice la pantalla.
 */
final class AccountRoute
{
    /**
     * @param  string  $account  `cha_…`
     * @return array{user?: string, team?: string}|null null si lo decide el resto de las reglas
     */
    public static function of(Workspace $workspace, string $account): ?array
    {
        foreach (InboxRouting::rules($workspace) as $rule) {
            if ($rule['when'] === ['account' => $account]) {
                return $rule['to'];
            }
        }

        return null;
    }

    /**
     * @param  array{user?: string, team?: string}|null  $to  null para dejárselo a las demás reglas
     *
     * @throws ValidationException
     */
    public static function set(Workspace $workspace, string $account, ?array $to): void
    {
        $problem = $to !== null ? self::problem($workspace, $to) : null;
        if ($problem !== null) {
            throw ValidationException::withMessages(['to' => $problem]);
        }
        DB::transaction(function () use ($workspace, $account, $to): void {
            $fresh = Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $rules = InboxRouting::rules($fresh);
            $mine = fn (array $rule): bool => $rule['when'] === ['account' => $account];
            $new = $to !== null ? ['when' => ['account' => $account], 'to' => $to] : null;
            $kept = array_values(array_filter($rules, fn (array $r): bool => ! $mine($r)));
            if ($new !== null && count($kept) >= InboxRouting::MAX_RULES) {
                throw ValidationException::withMessages(['to' => __('Ya tienes :max reglas de reparto. Quita una en Conversaciones → Ajustes para agregar esta.', ['max' => InboxRouting::MAX_RULES])]);
            }
            $next = $new !== null ? [$new, ...$kept] : $kept;
            if ($next !== $rules) {
                $settings = (array) ($fresh->settings ?? []);
                $settings['inbox'] = array_replace((array) ($settings['inbox'] ?? []), ['rules' => $next]);
                $fresh->forceFill(['settings' => $settings])->save();
            }
            $workspace->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    /** @param array{user?: string, team?: string} $to */
    private static function problem(Workspace $workspace, array $to): ?string
    {
        if (isset($to['team'])) {
            return InboxTeam::findByPublicId($to['team']) === null ? (string) __('Ese equipo ya no existe.') : null;
        }
        $user = PrefixedId::decode(User::ID_PREFIX, (string) ($to['user'] ?? ''));

        return $user === null || ! in_array($user, AssignConversation::agents($workspace->id), true) ? (string) __('Esa persona no atiende la bandeja.') : null;
    }
}
