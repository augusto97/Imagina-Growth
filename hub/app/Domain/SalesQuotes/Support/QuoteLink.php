<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Support;

use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Str;

/**
 * El enlace de una cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.2): el mismo para todas sus versiones. La clave es su código
 * con una firma de la app: no se guarda, no se adivina y no sirve en otro negocio. `/cotizacion/` no se escribe en los registros del
 * servidor (`infra/caddy/Caddyfile`).
 *
 * Quien lo tenga puede verla, así que la página no muestra el teléfono, el correo ni nada más de la persona. Y en el mensaje de una
 * automatización o una campaña (0.93.0) no se cambia por un enlace rastreado, que la guardaría en claro: sale corto con esta misma clave,
 * `/c/{clave}` (`LinkRewriter`, `follow`), igual que el de un caso.
 */
final class QuoteLink
{
    /** 26 letras del código y 38 de la firma. */
    public const PATTERN = '[0-9A-Za-z]{64}';

    private const IN_URL = '#^https?://[^/]+/p/[^/]+/cotizacion/('.self::PATTERN.')(?:[/?\#]|$)#';

    public static function url(Workspace $ws, SalesQuote $quote): string
    {
        return BookingSettings::origin($ws).'/p/'.BookingSettings::publicKey($ws).'/cotizacion/'.self::token($quote);
    }

    public static function token(SalesQuote $quote): string
    {
        $id = strtoupper($quote->id);

        return $id.substr(hash_hmac('sha256', 'igr-sales-quote|'.$quote->workspace_id.'|'.$id, (string) config('app.key')), 0, 38);
    }

    /**
     * La cotización de esa clave; null si no existe, es de otro negocio o el cliente no la puede ver (un borrador, una plantilla o la de
     * alguien que pidió borrar sus datos). Corre con el espacio de trabajo activo.
     */
    public static function find(Workspace $ws, string $token): ?SalesQuote
    {
        if (preg_match('/^'.self::PATTERN.'$/', $token) !== 1 || ! Str::isUlid($id = substr($token, 0, 26))) {
            return null;
        }
        $quote = SalesQuote::query()->where('workspace_id', $ws->id)->find($id);

        return $quote !== null && hash_equals(self::token($quote), $token) && $quote->sent_at !== null && $quote->contact_id !== null ? $quote : null;
    }

    /** La clave que lleva esa dirección, si es la página de una cotización. */
    public static function tokenIn(string $url): ?string
    {
        return preg_match(self::IN_URL, $url, $m) === 1 ? $m[1] : null;
    }

    /** A dónde lleva `/c/{clave}`; null si no es de ninguna cotización o el cliente no la puede ver. */
    public static function follow(string $token): ?string
    {
        $quote = SalesQuote::withoutWorkspaceScope()->find(substr($token, 0, 26));
        $ws = $quote !== null ? Workspace::query()->find($quote->workspace_id) : null;

        return $ws === null ? null : app(CurrentWorkspace::class)->run($ws, fn (): ?string => self::find($ws, $token) !== null ? self::url($ws, $quote) : null);
    }
}
