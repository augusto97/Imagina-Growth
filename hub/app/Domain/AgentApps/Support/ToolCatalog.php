<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Support;

use App\Domain\AgentApps\Mcp\ToolList;
use App\Domain\Intelligence\Ai\Support\UntrustedText;

/**
 * La lista de lo que una app sabe hacer, como la guardamos (0.90.0, docs/diseno/conexiones-abiertas.md §4): limpia, recortada y con lo que pide
 * cada una ya en nuestra forma. Es para mostrársela a una persona; a la IA solo le llega lo que ella prenda.
 *
 * Una herramienta: `name`, su nombre exacto (con el que se le pide) · `title`, cómo la llamamos · `about`, lo que la app dice de ella ·
 * `reads` y `destroys`, lo que **dice** (null: no dice): sirve para proponer un permiso, no para darlo · `fields` y `more` (`ToolSchemaReader`) ·
 * `why`, por qué el agente no la puede usar · `hash`, para saber si cambió mientras alguien la miraba.
 */
final class ToolCatalog
{
    /** Por qué una no se puede ofrecer: pide un archivo, demasiados datos obligatorios, datos de una forma que no sabemos llenar o no tiene un nombre que sirva. */
    public const WHY = ['files', 'too_many', 'shape', 'name'];

    private const NAME_MAX = 128;

    private const ABOUT_MAX = 2000;

    /** @return list<array<string, mixed>> */
    public static function from(ToolList $list): array
    {
        return array_map(self::one(...), $list->tools);
    }

    /**
     * @param  array<string, mixed>  $tool  tal cual la manda la app
     * @return array<string, mixed>
     */
    public static function one(array $tool): array
    {
        $name = (string) $tool['name'];
        $says = is_array($tool['annotations'] ?? null) ? $tool['annotations'] : [];
        $title = is_string($tool['title'] ?? null) ? $tool['title'] : (is_string($says['title'] ?? null) ? $says['title'] : null);
        $read = ToolSchemaReader::read($tool['inputSchema'] ?? null);
        $usable = mb_strlen($name) <= self::NAME_MAX && mb_check_encoding($name, 'UTF-8') && UntrustedText::clean($name) === $name;
        $about = is_string($tool['description'] ?? null) ? trim(UntrustedText::safe(mb_substr($tool['description'], 0, self::ABOUT_MAX * 2))) : '';
        $reads = is_bool($says['readOnlyHint'] ?? null) ? $says['readOnlyHint'] : null;
        // «Puede borrar» no dice nada de una que solo consulta (hay apps que mandan los dos); en las demás, la que borra cambia algo.
        $destroys = $reads !== true && is_bool($says['destructiveHint'] ?? null) ? $says['destructiveHint'] : null;
        $out = [
            'name' => $usable ? $name : mb_substr(UntrustedText::clean(mb_scrub($name, 'UTF-8')), 0, self::NAME_MAX),
            'title' => ToolWords::name($name, $title),
            'about' => $about !== '' ? mb_substr($about, 0, self::ABOUT_MAX) : null,
            'reads' => $destroys === true ? false : $reads, 'destroys' => $destroys,
            'fields' => $read['fields'], 'more' => $read['more'],
            'why' => $usable ? $read['why'] : 'name',
        ];

        return $out + ['hash' => self::hash($out)];
    }

    /** @param  array<string, mixed>  $tool */
    private static function hash(array $tool): string
    {
        return substr(sha1((string) json_encode($tool, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 0, 16);
    }

    /** Por qué no se puede usar, en palabras. */
    public static function why(?string $why): ?string
    {
        if ($why === null) {
            return null;
        }

        return match ($why) {
            'files' => __('Pide un archivo, y tu agente no puede mandar archivos a otra app.'),
            'too_many' => __('Pide más de :max datos obligatorios: es demasiado para un chat.', ['max' => ToolFields::MAX]),
            'name' => __('Su nombre no es válido y no se puede llamar.'),
            default => __('Pide datos de una forma que tu agente no sabe llenar.'),
        };
    }

    /**
     * Lo que se propone al prenderla: si la app dice que solo consulta, que la use sola; si no lo dice, que pregunte al equipo. Decide la persona.
     *
     * @param  array<string, mixed>  $tool
     * @return array{name: string, when: string|null, kind: string, permission: string}
     */
    public static function proposal(array $tool): array
    {
        $reads = $tool['reads'] === true;

        return ['name' => $tool['title'], 'when' => ToolWords::when($tool['name']), 'kind' => $reads ? 'read' : 'write', 'permission' => $reads ? 'alone' : 'team'];
    }
}
