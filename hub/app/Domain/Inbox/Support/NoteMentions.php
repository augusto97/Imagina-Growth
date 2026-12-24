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
 *   también sus primeras palabras si no hay otra persona ni equipo que empiece igual («@Laura», «@Juan Pablo»): quien no usa la lista
 *   también avisa.
 * - Si hay dos iguales, manda la que se eligió en la lista (`picked`). Sin elegirla no se adivina: queda en `which` y se le dice a
 *   quien escribió la nota.
 * - Un correo («ventas@…») o el usuario de una red («@laura.gomez») no nombran a nadie.
 *
 * El panel reconoce igual (`features/inbox/mentions/names.ts`): lo que cambie aquí cambia allá.
 */
final class NoteMentions
{
    /** A cuántos se nombra en una nota, como mucho (personas y equipos). */
    public const MAX = 20;

    /** El nombre sigue («@Anabel» no es «@Ana») o es el usuario de una red («@laura_gomez», «@laura.gomez»). */
    private const GOES_ON = '/^(?:[\p{L}\p{N}_]|[.\-][\p{Ll}\p{N}])/u';

    /**
     * @param  list<string>  $picked  lo que se eligió en la lista (`usr_…`, `itm_…`), en orden
     * @return array{found: list<array{label: string, user?: string, team?: string}>, which: list<string>}
     */
    public static function read(string $workspaceId, string $body, array $picked = []): array
    {
        $chosen = array_values(array_filter(array_map(fn (string $id): ?string => PrefixedId::decode(User::ID_PREFIX, $id) ?? PrefixedId::decode(InboxTeam::ID_PREFIX, $id), $picked)));
        $found = [];
        $which = [];
        foreach (self::spots($workspaceId, $body) as ['label' => $label, 'hits' => $hits]) {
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

    /** El mismo texto con los nombres del equipo sin su «@»: así se guarda una instrucción para la IA, que escribe lo que lee el cliente. */
    public static function withoutAt(string $workspaceId, string $body): string
    {
        foreach (array_reverse(self::spots($workspaceId, $body)) as ['at' => $at]) {
            $body = substr_replace($body, '', $at, 1);
        }

        return $body;
    }

    /**
     * Cada nombre que hay en el texto y de quién puede ser: el completo más largo que calce o, si no hay, sus primeras palabras.
     *
     * @return list<array{at: int, label: string, hits: non-empty-array<string, array{kind: 'user'|'team', name: string}>}> `at`: dónde está su «@», en bytes
     */
    private static function spots(string $workspaceId, string $body): array
    {
        if (! str_contains($body, '@') || preg_match_all('/(?<![\p{L}\p{N}._%+\-@])@(?=[\p{L}\p{N}])/u', $body, $arrobas, PREG_OFFSET_CAPTURE) === 0) {
            return [];
        }
        $everyone = self::everyone($workspaceId);
        $spots = [];
        foreach ($arrobas[0] as [, $at]) {
            $rest = substr($body, $at + 1);
            $said = array_filter(array_map(fn (array $o): int => self::startsWith($rest, $o['name']) ? mb_strlen($o['name']) : 0, $everyone))
                ?: array_filter(array_map(fn (array $o): int => self::begins($rest, $o['name']), $everyone));
            if ($said === []) {
                continue;
            }
            $length = max($said);
            $hits = array_intersect_key($everyone, array_filter($said, fn (int $n): bool => $n === $length));
            if ($hits !== []) {
                $spots[] = ['at' => $at, 'label' => mb_substr($rest, 0, $length), 'hits' => $hits];
            }
        }

        return $spots;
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

    private static function startsWith(string $text, string $name): bool
    {
        $length = mb_strlen($name);

        return self::plain(mb_substr($text, 0, $length)) === self::plain($name) && preg_match(self::GOES_ON, mb_substr($text, $length, 2)) !== 1;
    }

    /** Cuánto del nombre hay, por palabras: «@Juan Pablo» de «Juan Pablo Ríos». No termina en una corta: en «@Ventas y @Ana», la «y» es de la nota. */
    private static function begins(string $text, string $name): int
    {
        for ($words = array_slice(explode(' ', $name), 0, -1); $words !== []; array_pop($words)) {
            $part = implode(' ', $words);
            if (mb_strlen(end($words)) >= (count($words) === 1 ? 2 : 3) && self::startsWith($text, $part)) {
                return mb_strlen($part);
            }
        }

        return 0;
    }

    private static function plain(string $text): string
    {
        return Str::ascii(mb_strtolower($text));
    }
}
