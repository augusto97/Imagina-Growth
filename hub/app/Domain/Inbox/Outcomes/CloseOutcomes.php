<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Outcomes;

use App\Domain\Boards\Support\BoardColumns;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Cómo puede terminar un chat (0.88.0, docs/diseno/equipo-en-orden.md §4) y si se pregunta al cerrarlo. **El único lugar que lee la lista
 * del negocio, la guarda y revisa lo que elige una persona**: `settings.inbox.close` = `{mode, outcomes: [{key, name?, color, archived?}]}`.
 *
 * - De fábrica hay seis (`FACTORY`). Su clave no cambia aunque el negocio les cambie el nombre: de ella cuelgan las cifras, la propuesta
 *   que sale de los datos (`OutcomeFacts`) y el cierre por inactividad. El nombre de fábrica no se guarda: así cambia con el idioma.
 * - Se ofrecen hasta ocho (`MAX`). Uno de fábrica que se quita, o uno propio que ya se usó, queda archivado: no se ofrece, pero sus cifras
 *   y su nombre siguen. Uno propio que nadie usó se borra.
 */
final class CloseOutcomes
{
    /** `ask`: preguntar cómo terminó (de fábrica) · `skip`: cerrar sin preguntar · `required`: no se cierra sin decirlo. */
    public const MODES = ['ask', 'skip', 'required'];

    /** Los que se ofrecen a la vez. */
    public const MAX = 8;

    /** Con los archivados. */
    public const KEEP = 60;

    public const NAME_MAX = 24;

    public const SOLD = 'sold';

    public const QUOTED = 'quoted';

    public const NO_REPLY = 'no_reply';

    /** Los de fábrica, en su orden, con su color de la paleta. */
    public const FACTORY = [self::SOLD => 'green', self::QUOTED => 'blue', 'resolved' => 'purple', 'expensive' => 'orange', 'unavailable' => 'yellow', self::NO_REPLY => 'gray'];

    /** @return array{mode: string, outcomes: list<array{key: string, name: string, color: string, archived: bool, factory: bool}>} los archivados, al final */
    public static function of(Workspace $workspace): array
    {
        $saved = (array) $workspace->setting('inbox.close', []);
        $rows = is_array($saved['outcomes'] ?? null) ? $saved['outcomes'] : null;
        $list = [];
        foreach ((array) $rows as $row) {
            $key = is_array($row) && is_string($row['key'] ?? null) ? $row['key'] : '';
            $name = is_array($row) && is_string($row['name'] ?? null) ? trim($row['name']) : '';
            if ($key === '' || isset($list[$key]) || ($name === '' && ! isset(self::FACTORY[$key]))) {
                continue;
            }
            $list[$key] = ['key' => $key, 'name' => $name !== '' ? $name : self::factoryName($key), 'color' => self::color($row['color'] ?? null, $key), 'archived' => ($row['archived'] ?? false) === true,
                'factory' => isset(self::FACTORY[$key])];
        }
        // Si el negocio ya armó su lista, uno de fábrica que no está en ella queda archivado (y se puede volver a usar).
        foreach (self::FACTORY as $key => $color) {
            $list[$key] ??= ['key' => $key, 'name' => self::factoryName($key), 'color' => $color, 'archived' => $rows !== null, 'factory' => true];
        }

        usort($list, self::archivedLast(...));

        return ['mode' => in_array($saved['mode'] ?? null, self::MODES, true) ? (string) $saved['mode'] : 'ask', 'outcomes' => $list];
    }

    /** @return list<array{key: string, name: string, color: string}> los que se ofrecen al cerrar, en su orden */
    public static function active(Workspace $workspace): array
    {
        return array_map(self::brief(...), array_values(array_filter(self::of($workspace)['outcomes'], fn (array $o): bool => ! $o['archived'])));
    }

    /** @return array<string, array{key: string, name: string, color: string}> todos por su clave, también los archivados: para mostrar */
    public static function map(Workspace $workspace): array
    {
        return array_column(array_map(self::brief(...), self::of($workspace)['outcomes']), null, 'key');
    }

    /** Lo que se guarda al cerrar solo si se está ofreciendo: `sold` archivado no se propone ni se pone. */
    public static function offered(Workspace $workspace, ?string $key): ?string
    {
        return $key !== null && in_array($key, array_column(self::active($workspace), 'key'), true) ? $key : null;
    }

    /**
     * Lo que eligió una persona al cerrar: uno de los que se ofrecen, o null («Cerrar sin resultado») si el negocio no lo pide.
     *
     * @throws ValidationException con el error en `outcome`
     */
    public static function pick(Workspace $workspace, ?string $key): ?string
    {
        $key = $key === '' ? null : $key;
        if ($key === null) {
            if (self::of($workspace)['mode'] === 'required') {
                throw ValidationException::withMessages(['outcome' => __('Elige cómo terminó el chat para cerrarlo.')]);
            }

            return null;
        }

        return self::offered($workspace, $key) ?? throw ValidationException::withMessages(['outcome' => __('Ese resultado ya no está en tu lista. Elige otro.')]);
    }

    /**
     * Lo que necesita el chat para preguntar al instante (`GET inbox/settings`, `close`).
     *
     * @return array{mode: string, outcomes: list<array{key: string, name: string, color: string}>, archived: list<array{key: string, name: string, color: string}>}
     */
    public static function options(Workspace $workspace): array
    {
        $all = self::of($workspace);

        return ['mode' => $all['mode'], 'outcomes' => self::active($workspace),
            'archived' => array_map(self::brief(...), array_values(array_filter($all['outcomes'], fn (array $o): bool => $o['archived'])))];
    }

    /**
     * La pantalla de ajustes «Al cerrar un chat».
     *
     * @return array{mode: string, outcomes: list<array{key: string, name: string, color: string, archived: bool, factory: bool, factory_name: string|null, used: bool}>, colors: list<string>, limits: array{active: int, name: int}}
     */
    public static function data(Workspace $workspace): array
    {
        $all = self::of($workspace);
        $used = self::used($workspace->id);

        return ['mode' => $all['mode'], 'outcomes' => array_map(fn (array $o): array => $o + ['factory_name' => $o['factory'] ? self::factoryName($o['key']) : null, 'used' => in_array($o['key'], $used, true)], $all['outcomes']),
            'colors' => BoardColumns::COLORS, 'limits' => ['active' => self::MAX, 'name' => self::NAME_MAX]];
    }

    /**
     * Lo que se guarda. Sin `outcomes`, solo cambia cómo se pregunta («No preguntar más» desde el chat).
     *
     * @param  array{mode: string, outcomes?: list<array<string, mixed>>|null}  $input
     * @return array{mode: string, outcomes?: list<array<string, mixed>>}
     *
     * @throws ValidationException
     */
    public static function normalize(Workspace $workspace, array $input): array
    {
        if (! isset($input['outcomes'])) {
            $rows = $workspace->setting('inbox.close.outcomes');

            return ['mode' => $input['mode']] + (is_array($rows) ? ['outcomes' => array_values($rows)] : []);
        }
        $current = array_column(self::of($workspace)['outcomes'], null, 'key');
        $sent = array_column($input['outcomes'], 'key');
        $list = [];
        foreach (array_values($input['outcomes']) as $i => $row) {
            $name = Str::squish((string) ($row['name'] ?? ''));
            $key = (string) ($row['key'] ?? '');
            if (! isset($current[$key]) || isset($list[$key])) {
                // Uno nuevo con el nombre de uno que ya no está en la lista es ese mismo: así sus cifras siguen juntas.
                $key = self::revived($current, [...$sent, ...array_keys($list)], $name) ?? BoardColumns::newKey([...array_keys($current), ...array_keys($list)]);
            }
            if ($name === '') {
                // Sin decir el nombre queda el que tenía; borrárselo a uno de fábrica le devuelve el suyo.
                $name = array_key_exists('name', $row) ? (isset(self::FACTORY[$key]) ? self::factoryName($key) : '') : ($current[$key]['name'] ?? '');
            }
            if ($name === '') {
                throw ValidationException::withMessages(["outcomes.{$i}.name" => __('Ponle nombre al resultado.')]);
            }
            if (mb_strlen($name) > self::NAME_MAX) {
                throw ValidationException::withMessages(["outcomes.{$i}.name" => __('El nombre tiene hasta :max letras.', ['max' => self::NAME_MAX])]);
            }
            $archived = ($row['archived'] ?? false) === true;
            foreach ($list as $other) {
                if (self::folded($other['name']) === self::folded($name)) {
                    throw ValidationException::withMessages(["outcomes.{$i}.name" => __('Ya hay un resultado «:name».', ['name' => $name])]);
                }
            }
            $list[$key] = ['key' => $key, 'name' => $name, 'color' => self::color($row['color'] ?? null, $key), 'archived' => $archived];
        }
        $active = count(array_filter($list, fn (array $o): bool => ! $o['archived']));
        if ($active === 0) {
            throw ValidationException::withMessages(['outcomes' => __('Deja al menos un resultado. Si no quieres que se pregunte, elige «Cerrar sin preguntar».')]);
        }
        if ($active > self::MAX) {
            throw ValidationException::withMessages(['outcomes' => __('Se ofrecen hasta :max resultados: más no se leen de un vistazo. Quita uno para agregar otro.', ['max' => self::MAX])]);
        }
        // Lo que ya no viene: los de fábrica y los que se usaron quedan archivados; uno propio que nadie usó se va.
        $used = self::used($workspace->id);
        $kept = fn (array $o): bool => isset(self::FACTORY[$o['key']]) || in_array($o['key'], $used, true);
        $names = array_map(fn (array $o): string => self::folded($o['name']), array_values($list));
        foreach (array_filter(array_diff_key($current, $list), $kept) as $key => $o) {
            $same = array_search(self::folded($o['name']), $names, true);
            if ($same !== false) {
                throw ValidationException::withMessages(["outcomes.{$same}.name" => __('Ya tienes «:name» entre los archivados. Vuelve a usar ese, o ponle otro nombre a este.', ['name' => $o['name']])]);
            }
            $list[$key] = ['key' => $key, 'name' => $o['name'], 'color' => $o['color'], 'archived' => true];
        }
        $list = array_filter($list, fn (array $o): bool => ! $o['archived'] || $kept($o));
        if (count($list) > self::KEEP) {
            throw ValidationException::withMessages(['outcomes' => __('Ya tienes muchos resultados archivados. Vuelve a usar uno y cámbiale el nombre.')]);
        }
        usort($list, self::archivedLast(...));

        return ['mode' => $input['mode'], 'outcomes' => array_map(function (array $o): array {
            // El nombre de fábrica no se guarda, para que cambie con el idioma y con las versiones.
            $own = ! isset(self::FACTORY[$o['key']]) || $o['name'] !== self::factoryName($o['key']);

            return ['key' => $o['key']] + ($own ? ['name' => $o['name']] : []) + ['color' => $o['color']] + ($o['archived'] ? ['archived' => true] : []);
        }, $list)];
    }

    /** @return list<string> las claves que tiene algún chat del negocio */
    public static function used(string $workspaceId): array
    {
        return array_values(array_map('strval', Conversation::query()->where('workspace_id', $workspaceId)->whereNotNull('outcome')->distinct()->pluck('outcome')->all()));
    }

    public static function factoryName(string $key): string
    {
        return (string) match ($key) {
            self::SOLD => __('Vendido'),
            self::QUOTED => __('Cotizado'),
            'resolved' => __('Resuelto'),
            'expensive' => __('Muy caro'),
            'unavailable' => __('No lo tenemos'),
            self::NO_REPLY => __('No respondió'),
            default => $key,
        };
    }

    /**
     * @param  array<string, array{key: string, name: string, color: string, archived: bool, factory: bool}>  $current
     * @param  array<array-key, mixed>  $sent  las claves que ya están en la lista
     */
    private static function revived(array $current, array $sent, string $name): ?string
    {
        foreach ($current as $key => $o) {
            if (! in_array($key, $sent, true) && self::folded($o['name']) === self::folded($name)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Los que se ofrecen, en su orden; después los archivados, en el suyo.
     *
     * @param  array{archived: bool}  $a
     * @param  array{archived: bool}  $b
     */
    private static function archivedLast(array $a, array $b): int
    {
        return $a['archived'] <=> $b['archived'];
    }

    /**
     * @param  array{key: string, name: string, color: string}  $o
     * @return array{key: string, name: string, color: string}
     */
    private static function brief(array $o): array
    {
        return ['key' => $o['key'], 'name' => $o['name'], 'color' => $o['color']];
    }

    private static function color(mixed $color, string $key): string
    {
        return is_string($color) && in_array($color, BoardColumns::COLORS, true) ? $color : (self::FACTORY[$key] ?? 'gray');
    }

    private static function folded(string $name): string
    {
        return mb_strtolower(Str::ascii(Str::squish($name)));
    }
}
