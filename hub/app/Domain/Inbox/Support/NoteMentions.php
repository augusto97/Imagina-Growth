<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Str;

/**
 * A quién nombra una nota interna (0.88.0, docs/diseno/equipo-en-orden.md §3): lee los «@Nombre» del texto. La nota se guarda tal como se
 * escribió, sin códigos: si alguien la copia en un mensaje, no sale nada raro.
 *
 * - Vale el nombre completo de quien atiende la bandeja o de un equipo («@Laura Gómez», «@Ventas»), con o sin tildes y mayúsculas, y
 *   también solo la primera palabra si no hay otra persona ni equipo que empiece igual («@Laura»): quien no usa la lista también avisa.
 * - Si hay dos iguales, manda la que se eligió en la lista (`picked`). Sin elegirla no se adivina: queda en `which` y se le dice a
 *   quien escribió la nota.
 * - Un correo («ventas@…») o el usuario de una red que no es de nadie del equipo no nombran a nadie.
 */
final class NoteMentions
{
    /** A cuántos se nombra en una nota, como mucho (personas y equipos). */
    public const MAX = 20;

    /**
     * @param  list<string>  $picked  lo que se eligió en la lista (`usr_…`, `itm_…`), en orden
     * @return array{found: list<array{label: string, user?: string, team?: string}>, which: list<string>}
     */
    public static function read(string $workspaceId, string $body, array $picked = []): array
    {
        if (! str_contains($body, '@') || preg_match_all('/(?<![\p{L}\p{N}._%+\-@])@(?=[\p{L}\p{N}])/u', $body, $at, PREG_OFFSET_CAPTURE) === 0) {
            return ['found' => [], 'which' => []];
        }
        $everyone = self::everyone($workspaceId);
        $chosen = array_values(array_filter(array_map(fn (string $id): ?string => PrefixedId::decode(User::ID_PREFIX, $id) ?? PrefixedId::decode(InboxTeam::ID_PREFIX, $id), $picked)));
        $found = [];
        $which = [];
        foreach ($at[0] as [, $offset]) {
            $rest = substr($body, $offset + 1);
            $hits = array_filter($everyone, fn (array $o): bool => self::startsWith($rest, $o['name']));
            if ($hits !== []) {
                $length = max(array_map(fn (array $o): int => mb_strlen($o['name']), $hits));
                $hits = array_filter($hits, fn (array $o): bool => mb_strlen($o['name']) === $length);
                $label = mb_substr($rest, 0, $length);
            } else {
                preg_match('/^[\p{L}\p{N}]{2,}/u', $rest, $word);
                $label = $word[0] ?? '';
                $hits = $label === '' ? [] : array_filter($everyone, fn (array $o): bool => self::plain(Str::before($o['name'], ' ')) === self::plain($label));
            }
            if (count($hits) > 1) {
                $ids = array_values(array_filter($chosen, fn (string $id): bool => isset($hits[$id])));
                $id = array_values(array_diff($ids, array_keys($found)))[0] ?? $ids[0] ?? null;
                if ($id === null) {
                    $which[$label] = $label;

                    continue;
                }
                $hits = [$id => $hits[$id]];
            }
            foreach ($hits as $id => $o) {
                $found[$id] ??= ['label' => $label, $o['kind'] => (string) $id];
            }
        }

        return ['found' => array_slice(array_values($found), 0, self::MAX), 'which' => array_values($which)];
    }

    /** @return array<string, array{kind: 'user'|'team', name: string}> quienes atienden la bandeja y los equipos, por id */
    private static function everyone(string $workspaceId): array
    {
        $out = [];
        foreach (User::query()->whereIn('id', AssignConversation::agents($workspaceId))->get(['id', 'name']) as $user) {
            $out[$user->id] = ['kind' => 'user', 'name' => Str::squish((string) $user->name)];
        }
        foreach (InboxTeam::query()->where('workspace_id', $workspaceId)->get(['id', 'name']) as $team) {
            $out[$team->id] = ['kind' => 'team', 'name' => Str::squish($team->name)];
        }

        return array_filter($out, fn (array $o): bool => $o['name'] !== '');
    }

    /** ¿El texto empieza por ese nombre completo? («@Ana» no es «@Anabel»). */
    private static function startsWith(string $text, string $name): bool
    {
        $length = mb_strlen($name);

        return self::plain(mb_substr($text, 0, $length)) === self::plain($name) && preg_match('/^[\p{L}\p{N}]/u', mb_substr($text, $length, 1)) !== 1;
    }

    private static function plain(string $text): string
    {
        return Str::ascii(mb_strtolower($text));
    }
}
