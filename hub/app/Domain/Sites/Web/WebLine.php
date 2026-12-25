<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;

/**
 * La línea de código que se pega una vez en una web que no es de WordPress (0.95.0, docs/diseno/en-cualquier-web.md §2). Es igual para todos los
 * visitantes y no cambia nunca: lo que se ajusta en la app viaja en el archivo que carga. Con la marca de la agencia sale de su dominio.
 */
final class WebLine
{
    /** El archivo que carga la línea. */
    public static function url(Site $site): string
    {
        return self::origin(Workspace::query()->findOrFail($site->workspace_id)).self::path($site);
    }

    /** De dónde sale todo lo de la línea: el dominio de la agencia o, si no tiene, el del hub. */
    public static function origin(Workspace $workspace): string
    {
        return BookingSettings::origin($workspace);
    }

    /** A dónde llegan los eventos: a la misma dirección, salvo que la ingesta tenga su propio dominio (`IGR_INGEST_URL`). */
    public static function endpoint(Workspace $workspace): string
    {
        $ingest = rtrim((string) config('igr.urls.ingest'), '/');
        $same = parse_url($ingest, PHP_URL_HOST) === parse_url((string) config('app.url'), PHP_URL_HOST);

        return ($same ? self::origin($workspace) : $ingest).'/v1/b';
    }

    /**
     * Las direcciones que una web con política de contenido (CSP) tiene que permitir en `script-src` y `connect-src`.
     *
     * @return list<string>
     */
    public static function origins(Workspace $workspace): array
    {
        return array_values(array_unique([self::origin($workspace), substr(self::endpoint($workspace), 0, -strlen('/v1/b'))]));
    }

    /** Lo que se copia y se pega. */
    public static function code(Site $site): string
    {
        return '<script async src="'.e(self::url($site)).'"></script>';
    }

    /**
     * ¿Ese HTML trae la línea de esta web? Vale también si la carga desde otra dirección nuestra (la de antes de que la agencia tuviera dominio) o si
     * la plataforma le cambió los atributos.
     */
    public static function in(string $html, Site $site): bool
    {
        return str_contains(html_entity_decode($html, ENT_QUOTES | ENT_HTML5), self::path($site));
    }

    /**
     * Las etiquetas de la página que cargan una línea nuestra (0.95.0): la clave de qué web es cada una y la de un solo uso que le puso la página, si
     * tiene. Las que están dentro de un comentario no cargan nada.
     *
     * @return list<array{key: string, nonce: string|null}>
     */
    public static function tags(string $html): array
    {
        $out = [];
        foreach (preg_match_all('~<script\b[^>]*>~i', (string) preg_replace('~<!--.*?-->~s', '', $html), $tags) > 0 ? $tags[0] : [] as $tag) {
            $tag = html_entity_decode($tag, ENT_QUOTES | ENT_HTML5);
            if (preg_match('~\bsrc\s*=\s*["\']?[^"\'\s>]*/p/(pk_[0-9a-z]{32})/web\.js(?=["\'\s>?\#])~', $tag, $key) === 1) {
                $out[] = ['key' => $key[1], 'nonce' => preg_match('~\snonce\s*=\s*["\']([^"\']+)["\']~i', $tag, $nonce) === 1 ? $nonce[1] : null];
            }
        }

        return $out;
    }

    /**
     * A dónde llama la web de alguien cuando tiene la línea: lo que carga y a dónde manda. Es lo que una web con reglas de seguridad tiene que permitir
     * (`PageRules`).
     *
     * @return array{files: list<string>, sends: list<string>}
     */
    public static function calls(Site $site): array
    {
        $workspace = Workspace::query()->findOrFail($site->workspace_id);

        return ['files' => [self::url($site)], 'sends' => [self::endpoint($workspace), self::origin($workspace).'/p/'.$site->public_key.'/widgets.json']];
    }

    private static function path(Site $site): string
    {
        return '/p/'.$site->public_key.'/web.js';
    }
}
