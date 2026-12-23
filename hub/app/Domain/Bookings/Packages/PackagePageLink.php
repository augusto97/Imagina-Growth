<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Packages;

use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;

/**
 * La dirección de la página de una compra (0.83.0, docs/diseno/paquetes-sesiones.md §3.1): a donde vuelve quien paga. La clave es el
 * código de la compra con una firma de la app: no se guarda, no se adivina y no sirve en otro negocio. Va dentro de `/cita/`, que ya
 * no se escribe en los registros del servidor (`infra/caddy/Caddyfile`).
 *
 * No es una credencial de la persona: la pasarela y quien pague por ella la tienen. Por eso esa página no muestra el enlace personal.
 */
final class PackagePageLink
{
    /** 26 letras del código y 38 de la firma. */
    private const PATTERN = '[0-9A-Za-z]{64}';

    public static function url(Workspace $ws, PackagePurchase $p): string
    {
        return BookingSettings::manageUrl($ws, 'paquete/'.self::token($p));
    }

    public static function token(PackagePurchase $p): string
    {
        $id = strtoupper($p->id);

        return $id.substr(hash_hmac('sha256', 'igr-package-page|'.$p->workspace_id.'|'.$id, (string) config('app.key')), 0, 38);
    }

    /** La compra de esa clave; null si no existe o es de otro negocio. Corre con el espacio de trabajo activo. */
    public static function find(Workspace $ws, string $token): ?PackagePurchase
    {
        if (preg_match('/^'.self::PATTERN.'$/', $token) !== 1 || ! Str::isUlid($id = substr($token, 0, 26))) {
            return null;
        }
        $purchase = PackagePurchase::query()->where('workspace_id', $ws->id)->find($id);

        return $purchase !== null && hash_equals(self::token($purchase), $token) ? $purchase : null;
    }
}
