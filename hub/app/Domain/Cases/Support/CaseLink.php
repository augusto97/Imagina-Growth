<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;

/**
 * El enlace de un caso (0.91.0, docs/diseno/casos-pqr-ayuda.md §4), donde el cliente ve en qué va sin crear una cuenta. La clave es su código
 * con una firma de la app: no se guarda, no se adivina y no sirve en otro negocio. `/caso/` no se escribe en los registros del servidor
 * (`infra/caddy/Caddyfile`).
 *
 * Quien lo tenga puede verlo, así que la página no muestra el teléfono, el correo ni nada del equipo.
 */
final class CaseLink
{
    /** 26 letras del código y 38 de la firma. */
    public const PATTERN = '[0-9A-Za-z]{64}';

    public static function url(Workspace $ws, SupportCase $case): string
    {
        return BookingSettings::origin($ws).'/p/'.BookingSettings::publicKey($ws).'/caso/'.self::token($case);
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
}
