<?php

declare(strict_types=1);

namespace App\Domain\Sites\Http;

use App\Domain\Cases\Http\Public\PublicCases;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\WebInstall;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Sites\Web\CheckWebLine;
use App\Domain\Sites\Web\InstallLink;
use App\Domain\Sites\Web\WebAddress;
use App\Domain\Sites\Web\WebCheckText;
use App\Domain\Sites\Web\WebGuide;
use App\Domain\Sites\Web\WebLine;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Ingest\Http\SiteResolver;
use App\Support\Net\PublicLimit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * La página para quien maneja la web (0.95.0, docs/diseno/en-cualquier-web.md §2.2): los pasos de su plataforma, el código y «Comprobar». Sin cuenta, sin
 * cookies y sin JavaScript para leerla. Del negocio solo salen su nombre, su logo y la dirección de esa web: cualquiera con el enlace la puede abrir.
 */
final class InstallPageController
{
    private const VIEWS_PER_MINUTE = 60;

    /** Comprobar desde aquí, por red y por web en diez minutos: aparte de los intentos que tiene el dueño en la app. */
    private const CHECKS = 10;

    private const CHECKS_PER_WEB = 20;

    public function __construct(private readonly SiteResolver $sites, private readonly PublicCases $page) {}

    /** GET /p/{publicKey}/instalar/{token}?web=wix */
    public function show(Request $request, string $publicKey, string $token): Response
    {
        if (PublicLimit::attempt([[PublicLimit::network('web-install', $request), self::VIEWS_PER_MINUTE, 60]]) !== null) {
            return $this->page->missing(null, 429);
        }

        return $this->open($publicKey, $token, fn (Workspace $workspace, Site $site, WebInstall $install): Response => $this->steps($request, $workspace, $site, $install));
    }

    /** POST /p/{publicKey}/instalar/{token} — «Comprobar»; vuelve a la página con lo que pasó, para que recargarla no lo repita. */
    public function check(Request $request, string $publicKey, string $token, CheckWebLine $check): Response
    {
        return $this->open($publicKey, $token, function (Workspace $workspace, Site $site, WebInstall $install) use ($request, $check): Response {
            $wait = PublicLimit::attempt([[PublicLimit::network('web-install-check', $request), self::CHECKS, 600], ['pub:web-install-check:site:'.$site->id, self::CHECKS_PER_WEB, 600]]);
            if ($wait !== null) {
                return $this->steps($request, $workspace, $site, $install, 429);
            }
            $web = self::chosen($request);
            // Los pasos que está mirando dicen cómo lo puso; lo que eligió el negocio no cambia.
            PublicCases::run($workspace, fn (): array => $check->handle($site, $web !== null && ($web === WebInstall::TAG_MANAGER || in_array($web, WebGuide::ONLY_TAG_MANAGER, true))));

            return (new RedirectResponse($request->url().'?'.http_build_query(['visto' => 1] + ($web !== null ? ['web' => $web] : [])).'#resultado', 303))->withHeaders(['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer']);
        });
    }

    /** @param  callable(Workspace, Site, WebInstall): Response  $do */
    private function open(string $publicKey, string $token, callable $do): Response
    {
        $site = $this->sites->byPublicKey($publicKey)[0] ?? null;
        $workspace = $site !== null && $site->install === SiteCapabilities::SCRIPT && $site->answers() ? Workspace::query()->find($site->workspace_id) : null;
        $install = $workspace !== null && preg_match('/^'.InstallLink::PATTERN.'$/', $token) === 1 && ! WorkspaceClosure::isClosed($workspace)
            ? PublicCases::run($workspace, fn (): ?WebInstall => InstallLink::find($site, $token)) : null;
        if ($site === null || $workspace === null || $install === null) {
            return $this->page->view('sites.install-gone', null, ['expired' => false], 404);
        }

        return InstallLink::alive($install) ? $do($workspace, $site, $install) : $this->page->view('sites.install-gone', $workspace, ['expired' => true], 410);
    }

    private function steps(Request $request, Workspace $workspace, Site $site, WebInstall $install, int $status = 200): Response
    {
        $chosen = self::chosen($request);
        $platform = $chosen ?? ($install->via === WebInstall::TAG_MANAGER && ! in_array($site->platform, WebGuide::ONLY_TAG_MANAGER, true) ? WebInstall::TAG_MANAGER : ($site->platform === 'woocommerce' ? 'wordpress' : $site->platform));
        // Lo que pasó al comprobar: solo a quien lo acaba de hacer.
        $check = $request->query('visto') !== null && $install->checked_at?->greaterThan(now()->subMinutes(10)) === true ? $install->last_check : null;

        return PublicCases::run($workspace, fn (): Response => $this->page->view('sites.install', $workspace, [
            'host' => WebAddress::labelOf($site->url),
            'code' => WebLine::code($site),
            'platform' => $platform,
            'guide' => WebGuide::for($platform),
            'platforms' => array_map(fn (array $guide): string => $guide['name'], WebGuide::all()),
            'works' => $site->isActive(),
            'says' => $check !== null ? WebCheckText::for($site, $check, guest: true) : null,
            'wait' => $status === 429,
            'path' => $request->url(),
            'chosen' => $chosen,
        ], $status));
    }

    /** La plataforma que eligió mirar; no cambia nada del negocio. */
    private static function chosen(Request $request): ?string
    {
        $web = $request->input('web');

        return is_string($web) && array_key_exists($web, WebGuide::all()) ? $web : null;
    }
}
