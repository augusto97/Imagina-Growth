<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use App\Domain\Intelligence\Ai\Support\LinkGuard;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * El enlace que manda el agente cuando la respuesta es larga (0.91.0, inteligencia.md §6): solo el de algo que está a la vista en la página de ayuda
 * en este momento. Sin la página, o si nada de lo que se muestra es largo, el agente no se entera de que existe: sus instrucciones quedan iguales.
 */
final class AnswerLinks
{
    /** Desde cuántas palabras ya no cabe en un mensaje de chat. */
    public const LONG = 120;

    /** Va en las instrucciones del agente, solo si hay algún enlace. */
    public const RULE = 'Respuestas largas: si lo que piden es largo de contar y ese dato trae su enlace (link), di lo principal en una o dos frases y cierra con «Aquí lo ves completo:» y ese enlace, copiado tal cual. '
        .'Si preguntaron algo puntual, contéstalo sin enlace. Uno por mensaje, y no lo repitas si ya lo mandaste. No escribas otra dirección de la página de ayuda.';

    private const NOTE = 'El link abre la respuesta completa: mándalo solo si lo que piden es largo de contar, después de decir lo principal.';

    /**
     * Lo largo que está a la vista, con su dirección.
     *
     * @return array<string, string> por `kns_…` o `profile:shipping`
     */
    public static function all(Workspace $workspace): array
    {
        if (! HelpSettings::for($workspace)['on']) {
            return [];
        }
        $page = null;
        $out = [];
        foreach (HelpCache::rows($workspace) as $row) {
            if ($row['words'] >= self::LONG) {
                $out[$row['ref']] = ($page ??= HelpLinks::page($workspace)).'/'.$row['slug'];
            }
        }

        return $out;
    }

    /** Lo que se le agrega a la nota de una búsqueda si alguno de sus resultados trae enlace, o nada. */
    public static function note(bool $any): string
    {
        return $any ? ' '.self::NOTE : '';
    }

    /**
     * Los enlaces a una página de ayuda que no abren nada en este negocio: inventados, de otro negocio, de algo que ya no se muestra o de la página
     * apagada. Los revisa `ReplyGuard` antes de que salga la respuesta.
     *
     * @return list<string>
     */
    public static function broken(string $text): array
    {
        $out = [];
        foreach (LinkGuard::links($text) as $link) {
            if (preg_match('~^(?:https?://)?[^/\s]+/p/([\w-]+)/ayuda(?:/([^?\#]*))?(?:[?\#]|$)~iu', $link, $m) === 1 && ! self::opens($m[1], trim($m[2] ?? '', '/'))) {
                $out[] = $link;
            }
        }

        return $out;
    }

    private static function opens(string $key, string $slug): bool
    {
        $workspace = app(CurrentWorkspace::class)->get();
        if ($workspace === null || ! HelpSettings::for($workspace)['on']
            || ($key !== $workspace->publicId() && ! Site::query()->where('workspace_id', $workspace->id)->where('public_key', $key)->exists())) {
            return false;
        }

        return $slug === '' || in_array($slug, array_column(HelpCache::rows($workspace), 'slug'), true);
    }
}
