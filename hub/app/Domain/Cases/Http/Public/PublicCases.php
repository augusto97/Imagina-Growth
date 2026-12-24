<?php

declare(strict_types=1);

namespace App\Domain\Cases\Http\Public;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Capture\Support\WhatsAppNumber;
use App\Domain\Onsite\Support\ReadableColor;
use App\Domain\Sites\Models\Site;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Ingest\Http\SiteResolver;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lo común de las páginas de los casos que ve el cliente (0.91.0, docs/diseno/casos-pqr-ayuda.md §4 y §5): el negocio por su clave, la marca con
 * colores que se leen en claro y en oscuro, y los encabezados.
 *
 * El enlace de un caso tiene que abrir años después: sirve aunque ese sitio se haya desconectado o la tienda tenga ya otra clave.
 */
final class PublicCases
{
    /** El fondo de la tarjeta en claro y en oscuro: contra él se mide el color del negocio. */
    private const CARDS = ['light' => '#ffffff', 'dark' => '#14171f'];

    public function __construct(private readonly PublicBooking $public, private readonly SiteResolver $sites, private readonly Branding $branding) {}

    /** @return array{0: Workspace, 1: Site|null}|null  null: la clave no existe o el negocio cerró */
    public function resolve(string $key): ?array
    {
        if (str_starts_with($key, 'pk_')) {
            $site = $this->sites->byPublicKey($key)[0] ?? null;
            $workspace = $site !== null ? Workspace::query()->find($site->workspace_id) : null;
            $found = $workspace !== null ? [$workspace, $site->isActive() ? $site : null] : null;
        } else {
            $found = $this->public->resolve($key);
        }

        return $found !== null && ! WorkspaceClosure::isClosed($found[0]) ? $found : null;
    }

    /** El alcance del sello del formulario (`FormStamp`). */
    public static function stampScope(Workspace $workspace): string
    {
        return 'cases:'.$workspace->id;
    }

    /**
     * Con el negocio activo y en su idioma.
     *
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    public static function run(Workspace $workspace, callable $do): mixed
    {
        return PublicBooking::run($workspace, $do);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  bool  $index  puede salir en Google
     */
    public function view(string $view, ?Workspace $workspace, array $data = [], int $status = 200, bool $index = false): Response
    {
        $nonce = Str::random(24);
        $render = function () use ($view, $workspace, $data, $status, $index, $nonce): Response {
            $business = $workspace !== null ? self::business($workspace) : '';

            return response()->view($view, $data + [
                'lang' => PublicBooking::lang($workspace),
                'business' => $business,
                'initial' => mb_strtoupper(mb_substr($business, 0, 1)),
                'logo' => $workspace !== null && str_starts_with($logo = BusinessProfile::logo($workspace), 'https://') ? $logo : null,
                'colors' => self::colors($this->accent($workspace)),
                'poweredBy' => $workspace !== null ? $this->branding->for($workspace)->name : null,
                'index' => $index,
                'nonce' => $nonce,
            ], $status);
        };
        $frames = implode(' ', $workspace !== null ? ["'self'", ...self::sites($workspace)] : ["'self'"]);

        return ($workspace !== null ? self::run($workspace, $render) : $render())->withHeaders([
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => $index ? 'all' : 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            // Solo se puede mostrar dentro de la web de ese negocio (el bloque del plugin). Donde existe esto, X-Frame-Options no se mira.
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' https: data: blob:; style-src 'unsafe-inline'; script-src 'nonce-{$nonce}'; connect-src 'self'; form-action 'self'; frame-ancestors {$frames}; base-uri 'none'",
        ]);
    }

    public function missing(?Workspace $workspace = null, int $status = 404): Response
    {
        return $this->view('cases.missing', $workspace, ['status' => $status, 'ways' => $workspace !== null ? self::run($workspace, fn (): array => self::ways($workspace)) : null], $status);
    }

    /** El nombre con el que el negocio se presenta. */
    public static function business(Workspace $workspace): string
    {
        $name = trim(BusinessProfile::for($workspace)['name']);

        return $name !== '' ? $name : trim((string) $workspace->name);
    }

    /**
     * Por dónde más se le puede escribir al negocio, para cuando el formulario no puede recibirlo. Corre con el espacio de trabajo activo.
     *
     * @return array{whatsapp: string|null, contact: string|null}
     */
    public static function ways(Workspace $workspace): array
    {
        $digits = WhatsAppNumber::digits($workspace, WhatsAppNumber::account(null));
        $contact = trim(BusinessProfile::for($workspace)['contact']);

        return ['whatsapp' => $digits !== null ? 'https://wa.me/'.$digits : null, 'contact' => $contact !== '' ? $contact : null];
    }

    /** El color del negocio; sin él, el de la agencia o el de siempre. */
    private function accent(?Workspace $workspace): string
    {
        $own = $workspace !== null ? BrandKit::color($workspace) ?? $this->branding->for($workspace)->primaryColor : null;

        return is_string($own) && preg_match('/^#[0-9a-fA-F]{6}$/', $own) === 1 ? $own : '#2563EB';
    }

    /**
     * Los colores de la página con cualquier color de marca: el texto que se lee encima del botón y, si el color se pierde contra la tarjeta
     * (un amarillo claro, un negro en modo oscuro), un borde y unas marcas que sí se ven.
     *
     * @return array{accent: string, text: string, light: array{edge: string, mark: string}, dark: array{edge: string, mark: string}}
     */
    public static function colors(string $accent): array
    {
        $on = fn (string $card, string $edge, string $mark): array => ReadableColor::ratio($accent, $card) >= 3 ? ['edge' => $accent, 'mark' => $accent] : ['edge' => $edge, 'mark' => $mark];

        return ['accent' => $accent, 'text' => ReadableColor::on($accent, '#FFFFFF'), 'light' => $on(self::CARDS['light'], '#6b7280', '#111827'), 'dark' => $on(self::CARDS['dark'], '#9ca3af', '#f3f4f6')];
    }

    /**
     * Las direcciones de la web del negocio, para `frame-ancestors`.
     *
     * @return list<string>
     */
    private static function sites(Workspace $workspace): array
    {
        $hosts = Site::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->get(['host', 'domains'])
            ->flatMap(fn (Site $site): array => [$site->host, ...array_values((array) ($site->domains ?? []))])
            ->map(fn (mixed $host): string => strtolower((string) $host))->filter(fn (string $host): bool => preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $host) === 1)->unique()->take(10)->values()->all();

        return array_values(array_map(fn (string $host): string => 'https://'.$host, $hosts));
    }
}
