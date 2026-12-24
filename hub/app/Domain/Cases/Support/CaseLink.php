<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Str;

/**
 * El enlace de un caso (0.91.0, docs/diseno/casos-pqr-ayuda.md §4), donde el cliente ve en qué va sin crear una cuenta. La clave es su código
 * con una firma de la app: no se guarda, no se adivina y no sirve en otro negocio. `/caso/` no se escribe en los registros del servidor
 * (`infra/caddy/Caddyfile`).
 *
 * Quien lo tenga puede verlo, así que la página no muestra el teléfono, el correo ni nada del equipo. Y en un mensaje no se cambia por un enlace
 * rastreado, que lo guardaría en claro: sale corto con esta misma clave, `/c/{clave}` (`LinkRewriter`, `follow`).
 */
final class CaseLink
{
    /** 26 letras del código y 38 de la firma. */
    public const PATTERN = '[0-9A-Za-z]{64}';

    private const LENGTH = 64;

    private const IN_URL = '#^https?://[^/]+/p/[^/]+/caso/('.self::PATTERN.')(?:[/?\#]|$)#';

    public static function url(Workspace $ws, SupportCase $case): string
    {
        return self::base($ws).self::token($case);
    }

    /** Lo que va antes de la clave. Es igual en todos los casos del negocio: para una lista se busca una sola vez. */
    public static function base(Workspace $ws): string
    {
        return BookingSettings::origin($ws).'/p/'.BookingSettings::publicKey($ws).'/caso/';
    }

    public static function token(SupportCase $case): string
    {
        $id = strtoupper($case->id);

        return $id.substr(hash_hmac('sha256', 'igr-support-case|'.$case->workspace_id.'|'.$id, (string) config('app.key')), 0, 38);
    }

    /** El caso de esa clave; null si no existe, es de otro negocio o la persona pidió borrar sus datos. Corre con el espacio de trabajo activo. */
    public static function find(Workspace $ws, string $token): ?SupportCase
    {
        if (preg_match('/^'.self::PATTERN.'$/', $token) !== 1 || ! Str::isUlid($id = substr($token, 0, 26))) {
            return null;
        }
        $case = SupportCase::query()->where('workspace_id', $ws->id)->find($id);

        return $case !== null && hash_equals(self::token($case), $token) && $case->contact_id !== null ? $case : null;
    }

    /** La clave que lleva esa dirección, si es la página de un caso. */
    public static function tokenIn(string $url): ?string
    {
        return preg_match(self::IN_URL, $url, $m) === 1 ? $m[1] : null;
    }

    /** ¿Ese código de `/c/` es la clave de un caso y no el de un enlace rastreado? */
    public static function isToken(string $code): bool
    {
        return strlen($code) === self::LENGTH;
    }

    /** A dónde lleva `/c/{clave}`; null si no es de ningún caso o la persona pidió borrar sus datos. */
    public static function follow(string $token): ?string
    {
        $case = SupportCase::withoutWorkspaceScope()->find(substr($token, 0, 26));
        $ws = $case !== null ? Workspace::query()->find($case->workspace_id) : null;

        return $ws === null ? null : app(CurrentWorkspace::class)->run($ws, fn (): ?string => self::find($ws, $token) !== null ? self::url($ws, $case) : null);
    }
}
