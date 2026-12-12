<?php

declare(strict_types=1);

namespace App\Domain\Platform\Branding;

use App\Domain\Agency\Models\AccountBranding;
use App\Domain\Agency\Models\CustomDomain;
use App\Domain\Agency\Support\AgencyBranding;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Http\Middleware\ResolveWorkspace;
use Illuminate\Http\Request;
use Throwable;

/**
 * Qué marca pinta el HTML del panel, en capas: fábrica → marca de la plataforma → marca blanca de la agencia. La de la
 * agencia (con `white_label`) manda en su dominio propio verificado y en los espacios de trabajo de sus clientes
 * (`/w/{ws}`) para quien es miembro. Con su color, los mismos tokens con AA (`BrandPalette`); sin color, los de la
 * plataforma. Los widgets y el chat de la web que ve el cliente final no pasan por aquí.
 */
final class BrandResolver
{
    public function __construct(private readonly PlatformBrandStore $store) {}

    public function forRequest(Request $request): ResolvedBrand
    {
        $platform = $this->store->current();
        try {
            $agency = $this->agencyByDomain($request);
            if ($agency !== null) {
                return $this->agencyBrand($platform, $agency, 'domain');
            }
            $agency = $this->agencyByWorkspace($request);
            if ($agency !== null) {
                return $this->agencyBrand($platform, $agency, 'workspace');
            }
        } catch (Throwable) {
            // Sin base (instalación) o sin tablas de la agencia: la marca de la plataforma.
        }

        return new ResolvedBrand($platform, null, 'platform');
    }

    /** La marca del dominio (para los manifiestos de la app instalada, que no saben de espacios de trabajo). */
    public function forHost(Request $request): ResolvedBrand
    {
        $platform = $this->store->current();
        try {
            $agency = $this->agencyByDomain($request);
        } catch (Throwable) {
            $agency = null;
        }

        return $agency !== null ? $this->agencyBrand($platform, $agency, 'domain') : new ResolvedBrand($platform, null, 'platform');
    }

    private function agencyByDomain(Request $request): ?AccountBranding
    {
        $host = strtolower($request->getHost());
        $panelHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        if ($host === '' || $host === $panelHost) {
            return null;
        }
        $accountId = CustomDomain::query()->where('host', $host)->where('purpose', 'panel')->where('status', 'verified')->value('account_id');

        return is_string($accountId) ? $this->whiteLabel($accountId) : null;
    }

    private function agencyByWorkspace(Request $request): ?AccountBranding
    {
        $user = $request->user();
        if (! $user instanceof User || preg_match('#^/w/(ws_[A-Za-z0-9]+)#', '/'.ltrim($request->path(), '/'), $m) !== 1) {
            return null;
        }
        $workspace = Workspace::findByPublicId($m[1]);
        if (! $workspace instanceof Workspace || ResolveWorkspace::roleFor($user, $workspace) === null) {
            return null;
        }

        return $this->whiteLabel((string) $workspace->account_id);
    }

    private function whiteLabel(string $accountId): ?AccountBranding
    {
        $b = AgencyBranding::forAccount($accountId);

        return $b !== null && $b->white_label ? $b : null;
    }

    /** @param 'domain'|'workspace' $source */
    private function agencyBrand(PlatformBrand $platform, AccountBranding $b, string $source): ResolvedBrand
    {
        $color = is_string($b->primary_color) && preg_match('/^#[0-9A-F]{6}$/i', $b->primary_color) === 1 ? strtoupper($b->primary_color) : null;
        $name = trim((string) $b->brand_name) !== '' ? trim((string) $b->brand_name) : $platform->name();
        $palette = $color !== null ? BrandPalette::derive($color) : null;
        $css = $palette !== null ? BrandPalette::css($palette, $platform->radius) : $platform->css();
        $markColor = $palette['swatches']['primary'] ?? $platform->markColor();

        return new ResolvedBrand($platform, [
            'name' => $name,
            'logo_url' => AgencyBranding::logoUrl($b),
            'color' => $color,
            'css' => $css,
            'favicon' => BrandMark::autoUrl($markColor, $name),
            'mark_color' => $markColor,
        ], $source);
    }
}
