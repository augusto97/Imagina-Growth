<?php

declare(strict_types=1);

namespace App\Domain\Platform\Legal\Http;

use App\Domain\Platform\Branding\PlatformBrandStore;
use App\Domain\Platform\Legal\Models\PlatformDeletionRequest;
use App\Domain\Platform\Legal\Support\LegalPages;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Throwable;

/**
 * Las páginas legales públicas de la plataforma (0.42.0): `/legal/privacidad`, `/legal/terminos` y
 * `/legal/borrado-de-datos` (con `?codigo=` muestra el estado de un pedido de borrado de Meta). Sin sesión ni cookies;
 * con la marca y los datos de la empresa de Plataforma → Ajustes → Páginas legales. Los textos son un punto de partida
 * **[validar con el abogado]** (docs/guias-conexiones.md §5).
 */
final class LegalPageController
{
    public function privacy(): View
    {
        return view('legal.privacy', $this->shared() + [
            'messagesDays' => (int) config('igr.retention.messages', 730),
        ]);
    }

    public function terms(): View
    {
        return view('legal.terms', $this->shared());
    }

    public function deletion(Request $request): View
    {
        $code = $request->query('codigo');
        $lookup = null;
        if (is_string($code) && trim($code) !== '') {
            $clean = strtoupper(trim($code));
            $found = preg_match('/^[A-Z0-9-]{4,24}$/', $clean) === 1
                ? PlatformDeletionRequest::query()->where('confirmation_code', $clean)->first()
                : null;
            $lookup = ['code' => mb_substr($clean, 0, 24), 'request' => $found];
        }

        return view('legal.deletion', $this->shared() + [
            'lookup' => $lookup,
            'days' => LegalPages::deletionDays(),
        ]);
    }

    /** @return array<string, mixed> */
    private function shared(): array
    {
        $logo = null;
        $logoDark = null;
        try {
            $brand = app(PlatformBrandStore::class)->current();
            $logo = $brand->logoLightUrl();
            $logoDark = $brand->logoDarkUrl();
        } catch (Throwable) {
            // Sin la tabla de la marca (instalación a medias): solo el nombre.
        }

        return [
            'brand' => LegalPages::brandName(),
            'logo' => $logo,
            'logoDark' => $logoDark,
            'company' => LegalPages::company(),
            'pages' => [
                'privacy' => LegalPages::privacyPage(),
                'terms' => LegalPages::termsPage(),
                'deletion' => LegalPages::deletionPage(),
            ],
        ];
    }
}
